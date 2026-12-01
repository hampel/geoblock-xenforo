<?php namespace Hampel\Geoblock\Maxmind;

use XF\App;
use XF\Util\File;


class DatabaseExtractor
{
	/** @var App */
	protected $app;

	/**
	 * MaxMind's current download endpoint. The edition is a path segment rather than a query
	 * parameter here, and the credentials go in an Authorization header rather than in the URL.
	 *
	 * @var string
	 */
	protected $downloadPrefix = "https://download.maxmind.com/geoip/databases";

	/**
	 * The endpoint every release before 1.7.0 used, and the one a forum with no account id still
	 * uses. MaxMind continues to serve it - measured 2026-10-20, where an unauthenticated request
	 * answers 401 "Invalid license key" rather than 404 - so it is a fallback and not a broken
	 * path. It carries the license key as a query parameter, which is the reason to move off it.
	 *
	 * @var string
	 */
	protected $legacyPrefix = "https://download.maxmind.com/app/geoip_download";

	/** @var string */
	protected $edition = "GeoLite2-Country";

	/** @var string */
	protected $suffix = "tar.gz";

	public function __construct(App $app)
	{
		$this->app = $app;
	}

	/**
	 * @param string $prefix
	 *
	 * @return void
	 */
	public function setDownloadPrefix($prefix)
	{
		$this->downloadPrefix = $prefix;
	}

	/**
	 * @param string $prefix
	 *
	 * @return void
	 */
	public function setLegacyPrefix($prefix)
	{
		$this->legacyPrefix = $prefix;
	}

	/**
	 * @param string $edition
	 *
	 * @return void
	 */
	public function setEdition($edition)
	{
		$this->edition = $edition;
	}

	/**
	 * @param string $suffix
	 *
	 * @return void
	 */
	public function setSuffix($suffix)
	{
		$this->suffix = $suffix;
	}

	/**
	 * Update the database on the filesystem with a new download from Maxmind
	 *
	 * @param string $licenseKey the Maxmind license key for the user
	 * @param string $destPath the path relative to the internal_data directory where we will store the mmdb file
	 * @param string $accountId the Maxmind account id, where the forum has one. Without it the
	 *                          legacy download URL is used. Appended rather than placed beside the
	 *                          license key it belongs with, so that a caller written against the
	 *                          two-argument form keeps working on the path it was written for
	 *
	 * @return bool
	 */
	public function updateDatabase($licenseKey, $destPath, $accountId = '')
	{
		$compressedDatabaseFile = $this->getTempFile();

		if (!$this->downloadDatabase($licenseKey, $accountId, $compressedDatabaseFile))
		{
			$this->cleanupDownload($compressedDatabaseFile);
			return false;
		}

		$extractedDatabasePath = $this->getTempDest();

		if (!$this->extractDatabase($compressedDatabaseFile, $extractedDatabasePath))
		{
			$this->cleanupDownload($compressedDatabaseFile);
			return false;
		}

		$abstractedDatabasePath = $this->getAbstractedTempDest();

		if (!$this->moveDatabase($abstractedDatabasePath, $destPath))
		{
			$this->cleanupDownload($compressedDatabaseFile);
			return false;
		}

		$this->cleanupDownload($compressedDatabaseFile);

		return $this->cleanupDatabase($abstractedDatabasePath);
	}

	/**
	 * Fetch the compressed database, by whichever of the two endpoints this forum is configured for.
	 *
	 * The authenticated path goes through the TRUSTED reader, and that is the opposite of what it
	 * looks like. MaxMind answers an authenticated download with a 302 to a presigned storage URL
	 * on another host, and the Authorization header must not follow it. XenForo's untrusted client
	 * is built with allow_redirects => false and requestUntrusted() forces it again per request, so
	 * XenForo follows the redirect itself, re-requesting with the options unchanged - which would
	 * send the credentials to that URL. The trusted client carries no such override, so Guzzle's own
	 * RedirectMiddleware runs, and it removes Authorization and Cookie on any cross-origin hop, a
	 * change of scheme included.
	 *
	 * What that costs is getUntrusted()'s SSRF protection, which is acceptable only because the
	 * host is a constant in this file and never anything a user supplies.
	 *
	 * @param string $licenseKey
	 * @param string $accountId
	 * @param string $dest The temp file the archive is streamed to
	 *
	 * @return bool
	 */
	protected function downloadDatabase($licenseKey, $accountId, $dest)
	{
		$reader = $this->app->http()->reader();

		if (!empty($accountId))
		{
			$response = $reader->get($this->buildAuthenticatedUrl(), [], $dest,
				['auth' => [$accountId, $licenseKey]], $error);
		}
		else
		{
			$response = $reader->getUntrusted($this->buildLegacyUrl($licenseKey), [], $dest, [], $error);
		}

		if (!$response)
		{
			\XF::logError('Geoblock: ' . $this->redactLicenseKey($error));
			return false;
		}

		return $this->checkResponse($response, $dest);
	}

	/**
	 * The reader reports transport failures through $error and hands back everything else, so an
	 * HTTP error status arrives here looking like a successful download - and until 1.7.0 it was
	 * treated as one: the error body was written to the temp file and the failure surfaced later as
	 * PharData being unable to read it. That message named neither the status nor the reason, and
	 * the reason is the whole of what an administrator needs, now that there are two credentials to
	 * get wrong and two endpoints to be refused by.
	 *
	 * @param \Psr\Http\Message\ResponseInterface $response
	 * @param string $file the temp file the body was streamed to
	 *
	 * @return bool
	 */
	protected function checkResponse($response, $file)
	{
		$status = $response->getStatusCode();

		if ($status >= 200 && $status <= 299)
		{
			return true;
		}

		\XF::logError(sprintf("Geoblock: Maxmind refused the database download with HTTP %s: %s",
			$status, $this->responseExcerpt($file)));

		return false;
	}

	/**
	 * MaxMind answers a refused download with a plain-text line naming the problem - a bad license
	 * key, a bad account id, a legal block - and that line is the only thing that says what to fix.
	 * The reader streams a body to its sink rather than keeping it, so it is read back from the temp
	 * file.
	 *
	 * Only text is quoted into the error log: anything can be in the way of the request - a proxy, a
	 * captive portal, a WAF - and a page of binary in the server error log helps nobody. Redacted
	 * for the same reason the transport message is.
	 *
	 * @param string $file
	 *
	 * @return string
	 */
	protected function responseExcerpt($file)
	{
		$body = (string) @file_get_contents($file, false, null, 0, 512);
		$body = trim(preg_replace('/\s+/', ' ', $body) ?? '');

		if ($body === '' || !preg_match('//u', $body) || preg_match('/[\x00-\x08\x0e-\x1f]/', $body))
		{
			return '(no readable response body)';
		}

		return $this->redactLicenseKey($body);
	}

	/**
	 * Remove the license key from anything on its way to the server error log.
	 *
	 * The key is a query parameter of the download URL, and Guzzle ends a transport failure's
	 * message with "for <the full URL>" - so a DNS failure, a refused connection, a timeout or a
	 * bad certificate during the weekly cron would otherwise write the key verbatim into
	 * xf_error_log, where any administrator can read it and from where an add-on that mirrors the
	 * error log would forward it. Listener::adminApiRedaction() declares this key as the add-on's
	 * only secret; this is the other route out, and it has to be closed here rather than there.
	 *
	 * Matched on the parameter name rather than on the key's value, so it still redacts when the
	 * value is not to hand and keeps working if the download URL changes shape.
	 *
	 * On the authenticated path the key is a header and never appears in the URL, so there is
	 * nothing here for this to find - which is the other reason that path is worth moving to.
	 *
	 * @param string|null $message
	 *
	 * @return string
	 */
	protected function redactLicenseKey($message)
	{
		// preg_replace() returns null on failure, and the unredacted message must not be the fallback
		return preg_replace('/(license_key=)[^&\s]*/i', '$1***', (string) $message)
			?? '(message withheld: it could not be redacted)';
	}

	/**
	 * @return string
	 */
	protected function buildAuthenticatedUrl()
	{
		return sprintf("%s/%s/download?suffix=%s", $this->downloadPrefix, $this->edition, $this->suffix);
	}

	/**
	 * @param string $licenseKey
	 *
	 * @return string
	 */
	protected function buildLegacyUrl($licenseKey)
	{
		return sprintf("%s?edition_id=%s&license_key=%s&suffix=%s", $this->legacyPrefix, $this->edition, $licenseKey, $this->suffix);
	}

	/**
	 * @param string $source The downloaded archive
	 * @param string $dest The directory to extract into
	 *
	 * @return bool
	 */
	protected function extractDatabase($source, $dest)
	{
		// XenForo unregisters phar at start; restoring a wrapper that is already registered - by an
		// earlier download in this process, or by another add-on - is an E_NOTICE, which XenForo
		// turns into an exception
		if (!in_array('phar', stream_get_wrappers(), true))
		{
			stream_wrapper_restore('phar');
		}

		try
		{
			$archive = new \PharData($source);

			$db = $this->recurseArchive($archive);
		}
		catch (\UnexpectedValueException $e)
		{
			\XF::logException($e, false, "Geoblock: Could not read PharData [{$source}]: ");
			return false;
		}

		try
		{
			$archive->extractTo($dest, $db, true);
		}
		catch (\PharException $e)
		{
			\XF::logException($e, false, "Geoblock: Could not extract PharData from [{$source}] to [{$dest}]: ");
			return false;
		}

		return true;
	}

	/**
	 * @param string $source An abstracted directory holding the extracted archive
	 * @param string $dest The abstracted path the .mmdb is moved to
	 *
	 * @return bool
	 */
	protected function moveDatabase($source, $dest)
	{
		$fs = $this->app->fs();

		/** @var array<int, array{type: string, path: string, filesystem: string, extension?: string}> $contents flysystem 1.x's listing, which its MountManager does not type */
		$contents = $fs->listContents($source, true);

		foreach ($contents as $object)
		{
			if ($object['type'] == 'file' && ($object['extension'] ?? '') == 'mmdb')
			{
				$sourceFile = sprintf("%s://%s", $object['filesystem'], $object['path']);
				if ($fs->has($dest))
				{
					$fs->delete($dest);
				}
				return $fs->move($sourceFile, $dest);
			}
		}

		return false;
	}

	/**
	 * @param string $dir
	 *
	 * @return bool
	 */
	protected function cleanupDatabase($dir)
	{
		return $this->app->fs()->deleteDir($dir);
	}

	/**
	 * The name must stay unique per call. PHP caches Phar objects by path for the life of the
	 * process, so reusing one filename means a second update re-extracts the *first* archive
	 * whatever was actually downloaded - silently, and reporting success.
	 *
	 * @return string
	 */
	protected function getTempFile()
	{
		$filename = sprintf("%s-%s.%s", $this->edition, uniqid(), $this->suffix);

		return File::getNamedTempFile($filename);
	}

	/**
	 * @param string|null $file
	 *
	 * @return void
	 */
	protected function cleanupDownload($file)
	{
		if ($file && file_exists($file))
		{
			@unlink($file);
		}
	}

	/**
	 * @return string
	 */
	protected function getTempDest()
	{
		return sprintf("%s/maxmind", File::getTempDir());
	}

	/**
	 * @return string
	 */
	protected function getAbstractedTempPath()
	{
		$format = $this->app->config('tempDataPath');

		// XenForo's own default, should a config.php override it with something that is not a string
		return sprintf(is_string($format) ? $format : '%s/temp', 'internal-data://');
	}

	/**
	 * @return string
	 */
	protected function getAbstractedTempDest()
	{
		return sprintf("%s/maxmind", $this->getAbstractedTempPath());
	}

	/**
	 * @param \PharData $archive
	 * @param string $path
	 *
	 * @return string|null The .mmdb's path inside the archive, or null when it holds none
	 */
	protected function recurseArchive($archive, $path = '')
	{
		foreach ($archive as $contents)
		{
			if (!$contents instanceof \PharFileInfo)
			{
				continue;
			}

			if ($contents->isFile())
			{
				if ($contents->getExtension() == 'mmdb')
				{
					return "{$path}/" . $contents->getBasename();
				}
			}
			elseif ($contents->isDir())
			{
				return $this->recurseArchive(new \PharData($contents->getPathname()), $contents->getBasename());
			}
		}

		return null;
	}
}
