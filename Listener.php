<?php namespace Hampel\Geoblock;

use XF\App;
use XF\Container;
use Hampel\Geoblock\SubContainer\Maxmind;

class Listener
{
	/**
	 * @return void
	 */
	public static function appSetup(App $app)
	{
		$container = $app->container();

		$container['geoblock'] = function(Container $c) use ($app)
		{
			$class = $app->extendClass(Maxmind::class);
			return new $class($c, $app);
		};
	}

	/**
	 * @return void
	 */
	public static function appAdminSetup(App $app)
	{
		$container = $app->container();

		$container->factory('geoblock.test', function($class, array $params, Container $c) use ($app)
		{
			/** @var class-string<\Hampel\Geoblock\Test\AbstractTest> $class */
			$class = \XF::stringToClass($class, '\%s\Test\%s');
			$class = $app->extendClass($class);

			array_unshift($params, $app);

			return $c->createObject($class, $params, true);
		}, false);
	}

	/**
	 * @param string[] $providers
	 *
	 * @return void
	 */
	public static function spamUserProviders(\XF\SubContainer\Spam $container, \XF\Container $parentContainer, array &$providers)
	{
		/** @var Maxmind $api */
		$api = $parentContainer['geoblock'];

		if ($api->isConfigured())
		{
			$providers[] = 'Hampel\Geoblock:Geoblock';
		}
	}

	/**
	 * Declares which of this add-on's settings are secrets, so that the Admin API can show the
	 * rest of them. Until an add-on declares, every one of its text settings is withheld as a
	 * precaution - which here hid the country lists and the database path, none of which is
	 * sensitive, while the license key was protected only because its name happens to read like a
	 * credential.
	 *
	 * Two secrets, and they are the two halves of one credential: the license key, and the account
	 * id that is its username where the authenticated download endpoint is used. An account id
	 * cannot authenticate on its own, which is the argument for leaving it out - and the rule is to
	 * declare the login beside the password, because the pair is what the holder needs and only one
	 * of them is hard to guess. The database path is a path and the country lists are country
	 * codes, so neither is declared.
	 *
	 * No `config` entry: this add-on reads no config.php block of its own. It reads XenForo's
	 * tempDataPath, which is core's to declare and not ours to claim.
	 *
	 * This is not a dependency on Hampel/AdminApi. A code event no installed add-on defines is
	 * never fired, so on a forum without it this method is never called and costs nothing - keep
	 * it to strings and nothing from that add-on's namespace.
	 *
	 * @param array<string, array{options?: list<string>, config?: array<string, list<string>>}> $declarations
	 *
	 * @return void
	 */
	public static function adminApiRedaction(array &$declarations)
	{
		$declarations['Hampel/Geoblock'] = [
			'options' => ['geoblockLicenseKey', 'geoblockAccountId'],
		];
	}

	/**
	 * Declares the checks geoblock:validate runs, so that the Admin API can run them over HTTP on a
	 * forum nobody has a shell on. It returns each check's outcome and never a row's text, so the
	 * label here is the only description a reader sees: it is written for an administrator.
	 *
	 * Every check is marked safe to run over the API: each reads options, the filesystem or the
	 * local database file, and none writes, sends or calls MaxMind. Not a dependency, for the same
	 * reason as the redaction above. A check added to HealthCheck is declared here in the same
	 * commit; tests/Unit/ValidateDeclarationTest.php fails until it is.
	 *
	 * @param array<string, array{class: class-string, checks: array<string, array{label: string, method: string, api?: bool}>}> $validators
	 *
	 * @return void
	 */
	public static function adminApiValidate(array &$validators)
	{
		$validators['Hampel/Geoblock'] = [
			'class' => \Hampel\Geoblock\Check\HealthCheck::class,
			'checks' => [
				'test_mode' => ['label' => 'Test mode', 'method' => 'testMode', 'api' => true],
				'updates' => ['label' => 'Automatic database updates', 'method' => 'updates', 'api' => true],
				'endpoint' => ['label' => 'MaxMind download endpoint', 'method' => 'endpoint', 'api' => true],
				'database' => ['label' => 'GeoIP database file', 'method' => 'database', 'api' => true],
				'database_age' => ['label' => 'GeoIP database age', 'method' => 'age', 'api' => true],
				'lookup' => ['label' => 'Country lookup', 'method' => 'lookup', 'api' => true],
				'decisions' => ['label' => 'Registrations affected', 'method' => 'decisions', 'api' => true],
			],
		];
	}
}
