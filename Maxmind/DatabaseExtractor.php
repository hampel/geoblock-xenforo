<?php namespace Hampel\Geoblock\Maxmind;

use XF\App;
use XF\Util\File;


class DatabaseExtractor
{
	/** @var App */
	protected $app;

	protected $urlPrefix = "https://download.maxmind.com/app/geoip_download";

	protected $edition = "GeoLite2-Country";

	protected $suffix = "tar.gz";

	public function __construct(App $app)
	{
		$this->app = $app;
	}

	public function setPrefix($prefix)
	{
		$this->urlPrefix = $prefix;
	}

	public function setEdition($edition)
	{
		$this->edition = $edition;
	}

	public function setSuffix($suffix)
	{
		$this->suffix = $suffix;
	}

	/**
	 * Update the database on the filesystem with a new download from Maxmind
	 *
	 * @param $licenseKey the Maxmind lixense key for the user
	 * @param $destPath the path relative to the internal_data directory where we will store the mmdb file
	 *
	 * @return bool
	 */
	public function updateDatabase($licenseKey, $destPath)
	{
		$downloadUrl = $this->buildDownloadUrl($licenseKey);

		$compressedDatabaseFile = $this->getTempFile();

		if (!$this->downloadDatabase($downloadUrl, $compressedDatabaseFile))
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

	protected function downloadDatabase($source, $dest)
	{
		if(!$this->app->http()->reader()->getUntrusted($source, [], $dest, [], $error))
		{
			\XF::logError('Geoblock: ' . $this->redactLicenseKey($error));
			return false;
		}

		return true;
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
	 * @param string|null $message
	 *
	 * @return string
	 */
	protected function redactLicenseKey($message)
	{
		return preg_replace('/(license_key=)[^&\s]*/i', '$1***', (string) $message);
	}

	protected function buildDownloadUrl($licenseKey)
	{
		return sprintf("%s?edition_id=%s&license_key=%s&suffix=%s", $this->urlPrefix, $this->edition, $licenseKey, $this->suffix);
	}

	protected function extractDatabase($source, $dest)
	{
		stream_wrapper_restore('phar');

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

	protected function moveDatabase($source, $dest)
	{
		$fs = $this->app->fs();

		$contents = $fs->listContents($source, true);

		foreach ($contents as $object)
		{
			if ($object['type'] == 'file' && $object['extension'] == 'mmdb')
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

	protected function cleanupDatabase($dir)
	{
		return $this->app->fs()->deleteDir($dir);
	}

	/**
	 * The name must stay unique per call. PHP caches Phar objects by path for the life of the
	 * process, so reusing one filename means a second update re-extracts the *first* archive
	 * whatever was actually downloaded - silently, and reporting success.
	 */
	protected function getTempFile()
	{
		$filename = sprintf("%s-%s.%s", $this->edition, uniqid(), $this->suffix);

		return File::getNamedTempFile($filename);
	}

	protected function cleanupDownload($file)
	{
		if ($file && file_exists($file))
		{
			@unlink($file);
		}
	}

	protected function getTempDest()
	{
		return sprintf("%s/maxmind", File::getTempDir());
	}

	protected function getAbstractedTempPath()
	{
		return sprintf($this->app->config('tempDataPath'), 'internal-data://');
	}

	protected function getAbstractedTempDest()
	{
		return sprintf("%s/maxmind", $this->getAbstractedTempPath());
	}

	protected function recurseArchive($archive, $path = '')
	{
		foreach ($archive as $contents)
		{
			if ($contents->isFile())
			{
				if ($contents->getExtension() == 'mmdb')
				{
					return "{$path}/" . $contents->getBasename();
				}
			}
			elseif ($contents->isDir())
			{
				return $this->recurseArchive(new \PharData($contents), $contents->getBasename());
			}
		}
	}
}
