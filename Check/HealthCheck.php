<?php namespace Hampel\Geoblock\Check;

use GeoIp2\Exception\AddressNotFoundException;
use Hampel\Geoblock\Option\AccountId;
use Hampel\Geoblock\Option\Approved;
use Hampel\Geoblock\Option\AutoUpdate;
use Hampel\Geoblock\Option\DatabasePath;
use Hampel\Geoblock\Option\Denied;
use Hampel\Geoblock\Option\LicenseKey;
use Hampel\Geoblock\Option\ModerateOthers;
use Hampel\Geoblock\Option\RejectEu;
use Hampel\Geoblock\Option\TestMode;
use Hampel\Geoblock\SubContainer\Maxmind;
use XF\App;

/**
 * What geoblock:validate reports, kept apart from the command so that it is one caller of these
 * checks and not the only one.
 *
 * **Each public method returns rows of `[outcome, label, detail]`**, where the outcome is ok, warn,
 * fail or skip - the lines the command prints. The other caller is the Admin API, which runs the
 * checks `Listener::adminApiValidate()` declares and returns only the outcomes, never a label or a
 * detail. One class is what stops the command and the endpoint drifting apart.
 *
 * **A check with nothing to say returns no rows**, which the command prints as nothing and the
 * Admin API reports as skipped: the endpoint when nothing is downloaded, and the age and the lookup
 * when there is no database to read.
 *
 * **Nothing here writes or sends**, which is what lets every check be declared safe to run over
 * the API. The lookup goes to the reader directly rather than through getIpGeo(), which would write
 * the result into both caches. A check that throws is the caller's to report: the command logs it
 * and prints a failure, and the Admin API counts it as one.
 */
class HealthCheck
{
	public const OK = 'ok';
	public const WARN = 'warn';
	public const FAIL = 'fail';
	public const SKIP = 'skip';

	/** Days after which a database is old enough to say so. MaxMind publishes GeoLite2 weekly. */
	public const STALE_AFTER_DAYS = 30;

	public const PROOF_IP = '8.8.8.8';

	/** @var App */
	protected $app;

	public function __construct(App $app)
	{
		$this->app = $app;
	}

	/**
	 * Test mode is first because it makes every check after it describe something no registration
	 * will ever reach: getIpGeo() short-circuits to a canned result before the database is touched.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function testMode(): array
	{
		if (TestMode::isEnabled())
		{
			return [[self::WARN, 'test mode', 'on - every lookup returns a canned result, the database is not read']];
		}

		return [[self::OK, 'test mode', 'off']];
	}

	/**
	 * @return array<int, array{string, string, string}>
	 */
	public function updates(): array
	{
		if (!AutoUpdate::isEnabled())
		{
			return [
				[self::WARN, 'automatic updates', 'off - something else has to keep the database current'],
				[self::SKIP, 'license key', 'not needed while updates are managed externally'],
			];
		}

		if (empty(LicenseKey::get()))
		{
			return [
				[self::OK, 'automatic updates', 'on, weekly'],
				[self::FAIL, 'license key', 'not set - the database can never be updated'],
			];
		}

		return [
			[self::OK, 'automatic updates', 'on, weekly'],
			[self::OK, 'license key', 'set'],
		];
	}

	/**
	 * Which of MaxMind's two download endpoints this forum would use, and the one row here that
	 * reports something no screen on the forum can tell an administrator.
	 *
	 * **No rows without a license key**, because then nothing is downloaded by this add-on at all.
	 * With a key and automatic updates off, geoblock:update-database is the external mechanism, and
	 * it takes the same endpoint the weekly task would, so the row is still worth printing.
	 *
	 * The legacy endpoint is a warning and not a failure, because it works: it is what every
	 * release before 1.7.0 used and MaxMind still serves it. What earns it a row is that it carries
	 * the license key as a query parameter, and that MaxMind will withdraw it eventually with no
	 * notice this add-on can give at the time. Setting an account id ends both exposures.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function endpoint(): array
	{
		if (empty(LicenseKey::get()))
		{
			return [];
		}

		if (AccountId::get() === '')
		{
			return [[self::WARN, 'endpoint', 'legacy, with the license key in the URL - set the account id to use the current one']];
		}

		return [[self::OK, 'endpoint', 'current, authenticated with the account id']];
	}

	/**
	 * @return array<int, array{string, string, string}>
	 */
	public function database(): array
	{
		if (empty(DatabasePath::get()))
		{
			return [[self::FAIL, 'database path', 'not set']];
		}

		$geoblock = $this->geoblock();

		if (!$geoblock->isConfigured())
		{
			return [[self::FAIL, 'database file', "not found at {$geoblock->databaseAbstracted()}"]];
		}

		return [[self::OK, 'database file', (string) $geoblock->databaseAbstracted()]];
	}

	/**
	 * The check that earns the command. A database that stops being updated keeps answering, with
	 * last year's data, and nothing else reports it - not the ACP, which shows the build date
	 * without judging it, and not the weekly cron, which is silent when updates are managed
	 * externally.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function age(): array
	{
		if (!$this->hasDatabase())
		{
			return [];
		}

		$metadata = $this->geoblock()->maxmind()->metadata();

		$description = $metadata->description['en'] ?? $metadata->databaseType;
		$rows = [[self::OK, 'readable', $description]];

		$built = (int) $metadata->buildEpoch;
		$days = (int) floor((\XF::$time - $built) / 86400);
		$on = gmdate('Y-m-d', $built);

		$rows[] = $days > self::STALE_AFTER_DAYS
			? [self::WARN, 'age', "built {$on}, {$days} days ago - lookups are answering with stale data"]
			: [self::OK, 'age', "built {$on}, {$days} days ago"];

		return $rows;
	}

	/**
	 * @return array<int, array{string, string, string}>
	 */
	public function lookup(): array
	{
		if (!$this->hasDatabase())
		{
			return [];
		}

		try
		{
			$record = $this->geoblock()->maxmind()->country(self::PROOF_IP);
		}
		catch (AddressNotFoundException $e)
		{
			return [[self::WARN, 'lookup', self::PROOF_IP . ' is not in this database']];
		}

		$iso = $record->country->isoCode ?: $record->registeredCountry->isoCode;

		return [[self::OK, 'lookup', self::PROOF_IP . ' resolves to ' . ($iso ?: 'no country')]];
	}

	/**
	 * Whether any answer would change anything. Every list empty with non-listed countries allowed
	 * and EU rejection off is a working add-on that blocks nobody, which is a warning and not a
	 * failure: it is also exactly how a fresh install looks.
	 *
	 * @return array<int, array{string, string, string}>
	 */
	public function decisions(): array
	{
		$approved = Approved::get();
		$denied = Denied::get();

		if (!$denied && !ModerateOthers::isEnabled() && !RejectEu::isEnabled())
		{
			return [[self::WARN, 'blocking', 'nothing is denied, moderated or rejected - no registration is affected']];
		}

		$parts = [];
		if ($denied)
		{
			$parts[] = count($denied) . ' denied';
		}
		if ($approved)
		{
			$parts[] = count($approved) . ' approved';
		}
		if (ModerateOthers::isEnabled())
		{
			$parts[] = 'non-listed moderated';
		}
		if (RejectEu::isEnabled())
		{
			$parts[] = 'EU rejected';
		}

		return [[self::OK, 'blocking', implode(', ', $parts)]];
	}

	protected function hasDatabase(): bool
	{
		return !empty(DatabasePath::get()) && $this->geoblock()->isConfigured();
	}

	protected function geoblock(): Maxmind
	{
		return $this->app->get('geoblock');
	}
}
