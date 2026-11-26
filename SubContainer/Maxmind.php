<?php namespace Hampel\Geoblock\SubContainer;

use GeoIp2\Database\Reader;
use GeoIp2\Exception\GeoIp2Exception;
use Hampel\Geoblock\IpGeo;
use Hampel\Geoblock\Maxmind\DatabaseExtractor;
use Hampel\Geoblock\Option\AccountId;
use Hampel\Geoblock\Option\DatabasePath;
use Hampel\Geoblock\Option\TestMode;
use Hampel\Geoblock\Option\LicenseKey;
use MaxMind\Db\Reader\InvalidDatabaseException;
use XF\Container;
use XF\SubContainer\AbstractSubContainer;

class Maxmind extends AbstractSubContainer
{
	/**
	 * @return void
	 */
	public function initialize()
	{
		$container = $this->container;

		$container['database.canonical'] = function($c)
		{
			return DatabasePath::getCanonicalPath();
		};

		$container['database.abstracted'] = function($c)
		{
			return DatabasePath::getAbstractedPath();
		};

		$container['maxmind'] = function($c)
		{
			// no path is a missing file to the reader, which says so, rather than a TypeError
			return new Reader((string) $this->databaseCanonical());
		};

		$container['extractor'] = function(Container $c)
		{
			return new DatabaseExtractor($this->app);
		};
	}

	/**
	 * Whether lookups can happen, which is a question about the database file and not about the
	 * license key. The key is what DOWNLOADS the database - updateDatabase() checks it, and reports
	 * when it is missing - so requiring it here conflated "can fetch a database" with "has one".
	 * That cost the add-on its whole purpose on any forum holding a database it did not download
	 * itself: no license key meant no spam provider registered and no lookup reaching the reader,
	 * silently. Before 1.5.0 there was no way to get into that state through the add-on; the option
	 * to manage updates externally is what creates it.
	 *
	 * @return bool
	 */
	public function isConfigured()
	{
		return !empty(DatabasePath::get())
			&& $this->app->fs()->has((string) $this->databaseAbstracted());
	}

	/**
	 * @param string $ip
	 * @param bool $bypassCache
	 *
	 * @return null|IpGeo
	 */
	public function getIpGeo($ip, $bypassCache = false)
	{
		if (TestMode::isEnabled())
		{
			return new IpGeo('10.0.0.1', 'XX', 'Test Mode');
		}

		$repo = $this->repo();

		$geo = $repo->checkPrivateOrReserved($ip);
		if ($geo) return $geo;

		if (!$bypassCache)
		{
			$geo = $repo->getFromCache($ip);
			if ($geo) return $geo;

			$geo = $repo->getFromDb($ip);
			if ($geo)
			{
				$repo->updateCache($geo);
				return $geo;
			}
		}

		if ($this->isConfigured())
		{
			$geo = $this->getFromMaxmindDb($ip);
			if ($geo)
			{
				$repo->updateDb($geo);
				$repo->updateCache($geo);
				return $geo;
			}
		}

		return null;
	}

	/**
	 * @return string|null
	 */
	public function databaseCanonical()
	{
		return $this->container['database.canonical'];
	}

	/**
	 * @return string|null
	 */
	public function databaseAbstracted()
	{
		return $this->container['database.abstracted'];
	}

	/**
	 * @return Reader
	 */
	public function maxmind()
	{
		return $this->container['maxmind'];
	}

	/**
	 * @return DatabaseExtractor
	 */
	public function databaseExtractor()
	{
		return $this->container['extractor'];
	}

	/**
	 * @param string $ip
	 *
	 * @return IpGeo|null
	 */
	protected function getFromMaxmindDb($ip)
	{
		try
		{
			return IpGeo::newFromModel($this->maxmind()->country($ip));
		}
		catch (GeoIp2Exception $e)
		{
			\XF::logException($e, false, "Geoblock: Error retrieving data from Maxmind GeoLite2 database for IP [$ip]: ");
		}
		catch (InvalidDatabaseException $e)
		{
			\XF::logException($e, false, "Geoblock: Invalid database error retrieving data from Maxmind GeoLite2 database for IP [$ip]: ");
		}

		return null;
	}

	/**
	 * @return \Hampel\Geoblock\Repository\GeoIp
	 */
	protected function repo()
	{
		return $this->app->repository('Hampel\Geoblock:GeoIp');
	}

	/**
	 * @param string $ip
	 *
	 * @return void
	 */
	protected function logError(\Exception $e, $ip = '')
	{
		\XF::logError('Geoblock: ' . \XF::phrase('geoblock_error', ['ip' => $ip, 'code' => $e->getCode(), 'message' => $e->getMessage()]));
	}

	/**
	 * Which of MaxMind's two download endpoints this forum would use. An account id selects the
	 * current one, where the credentials are an Authorization header; without one the legacy URL
	 * is used, which carries the license key as a query parameter and which MaxMind still serves.
	 *
	 * The account id is what decides it, and nothing else: there is no option to choose an
	 * endpoint, because a forum holding both halves of a credential has no reason to prefer the
	 * one that puts half of it in a URL.
	 *
	 * @return bool
	 */
	public function usesAuthenticatedDownload()
	{
		return AccountId::get() !== '';
	}

	/**
	 * @return bool Whether a database was downloaded and installed
	 */
	public function updateDatabase()
	{
		$licenseKey = LicenseKey::get();
		if (empty($licenseKey))
		{
			\XF::logError("Geoblock: Maxmind license key not configured");
			return false;
		}

		$dbPath = DatabasePath::getAbstractedPath();
		if (empty($dbPath))
		{
			\XF::logError("Geoblock: Maxmind database path not configured");
			return false;
		}

		$extractor = $this->databaseExtractor();

		// Both endpoints need the license key; the account id is what chooses between them, so an
		// empty one is a configuration and not a fault - see usesAuthenticatedDownload().
		return $extractor->updateDatabase($licenseKey, $dbPath, AccountId::get());
	}
}
