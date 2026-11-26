<?php namespace Tests\Feature;

use Hampel\Geoblock\Cli\Command\Config;
use Hampel\Geoblock\Cli\Command\UpdateDatabase;
use Hampel\Geoblock\Cli\Command\Validate;
use League\Flysystem\AdapterInterface;
use League\Flysystem\EventableFilesystem\EventableFilesystem;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;
use XF\FsMounts;

/**
 * geoblock:config and geoblock:validate.
 *
 * The exit contract is the one every tool here shares, and it is not the monitoring-plugin
 * numbering: 1 always means a failure, a warning is 0 unless --strict is given, and --strict makes
 * a warning 2 and changes nothing else.
 *
 * The age check is the reason validate exists, so it is tested both ways. The mock database was
 * built in 2020, so it is stale against real time; setTestTime() moves the clock next to its build
 * date to get the fresh case, which is the only way round that works - the fixture's build epoch
 * is inside the file and cannot be moved.
 */
class CommandsTest extends TestCase
{
	public function test_every_command_loads_and_is_named(): void
	{
		// XenForo instantiates every add-on's command classes just to build `cmd.php list`, so one
		// that cannot load takes the whole CLI down on that forum - not only this add-on's commands.
		$expected = [
			Config::class => 'geoblock:config',
			Validate::class => 'geoblock:validate',
			UpdateDatabase::class => 'geoblock:update-database',
		];

		foreach ($expected as $class => $name)
		{
			$command = new $class();

			$this->assertSame($name, $command->getName(), "{$class} is named wrongly");
			$this->assertNotSame('', $command->getDescription(), "{$class} has no description");
		}
	}

	public function test_config_reports_settings_and_never_the_license_key(): void
	{
		$this->setOptions([
			'geoblockLicenseKey' => 'super-secret-key-value',
			'geoblockDenied' => 'CN, RU',
		]);

		$tester = $this->runCommand(new Config());

		$this->assertSame(0, $tester->getStatusCode());

		$output = $tester->getDisplay();
		$this->assertStringNotContainsString('super-secret-key-value', $output,
			'config printed the license key, and its output gets pasted into tickets');
		$this->assertStringContainsString('license key', $output);
		$this->assertStringContainsString('CN RU', $output);
	}

	public function test_validate_fails_without_a_database(): void
	{
		$this->setRequiredOptions('key_foo', 'path_foo');

		$tester = $this->runCommand(new Validate());

		$this->assertSame(1, $tester->getStatusCode());
		$this->assertStringContainsString('[fail]', $tester->getDisplay());
	}

	public function test_validate_fails_when_updates_are_automatic_and_no_key_is_set(): void
	{
		$this->mockMmdb();
		$this->setOptions(['geoblockAutoUpdate' => true, 'geoblockLicenseKey' => '']);

		$tester = $this->runCommand(new Validate());

		$this->assertSame(1, $tester->getStatusCode());
		$this->assertStringContainsString('license key', $tester->getDisplay());
	}

	public function test_validate_skips_the_license_key_when_updates_are_external(): void
	{
		// The point of the option: no key is needed, so its absence must not be a failure. The
		// database ageing is still reported, which is what keeps this safe to offer.
		$this->mockMmdb();
		$this->setOptions([
			'geoblockAutoUpdate' => false,
			'geoblockLicenseKey' => '',
			'geoblockDenied' => 'CN',
		]);

		$tester = $this->runCommand(new Validate());

		$this->assertSame(0, $tester->getStatusCode(), 'a missing key is not a failure when updates are external');
		$this->assertStringContainsString('managed externally', $tester->getDisplay());
	}

	public function test_validate_warns_when_the_database_is_stale(): void
	{
		$this->mockMmdb();
		$this->setOptions(['geoblockDenied' => 'CN', 'geoblockLicenseKey' => 'key_foo']);

		// real time, against a fixture built in 2020
		$tester = $this->runCommand(new Validate());

		$this->assertSame(0, $tester->getStatusCode(), 'a stale database still works, so it is not a failure');
		$this->assertStringContainsString('stale data', $tester->getDisplay());
	}

	public function test_strict_turns_that_warning_into_exit_2(): void
	{
		$this->mockMmdb();
		$this->setOptions(['geoblockDenied' => 'CN', 'geoblockLicenseKey' => 'key_foo']);

		$tester = $this->runCommand(new Validate(), ['--strict' => true]);

		$this->assertSame(2, $tester->getStatusCode());
	}

	/**
	 * Every validate accepts --unattended, including this one, which sends nothing and therefore
	 * skips nothing. The flag exists so that `validate --strict --unattended` runs against every
	 * add-on; without the option declared, CommandTester and a real monitor both fail on an
	 * unknown option instead of running the checks.
	 */
	public function test_validate_accepts_unattended_and_behaves_identically(): void
	{
		$this->mockMmdb();
		$this->setOptions(['geoblockDenied' => 'CN', 'geoblockLicenseKey' => 'key_foo']);
		$this->setTestTime(1595663825 + 86400);

		$without = $this->runCommand(new Validate());
		$with = $this->runCommand(new Validate(), ['--unattended' => true]);

		$this->assertSame($without->getStatusCode(), $with->getStatusCode());
		$this->assertSame($without->getDisplay(), $with->getDisplay(),
			'the flag has nothing to skip here, so it must not change a single row');
	}

	public function test_the_monitor_command_line_runs_both_flags_together(): void
	{
		$this->mockMmdb();
		$this->setOptions(['geoblockDenied' => 'CN', 'geoblockLicenseKey' => 'key_foo']);

		// stale fixture, so --strict is the thing being read: the pair must stay orthogonal
		$tester = $this->runCommand(new Validate(), ['--strict' => true, '--unattended' => true]);

		$this->assertSame(2, $tester->getStatusCode());
	}

	public function test_validate_passes_with_a_fresh_database_and_blocking_configured(): void
	{
		$this->mockMmdb();
		$this->setOptions([
			'geoblockDenied' => 'CN',
			'geoblockLicenseKey' => 'key_foo',
			'geoblockAccountId' => '123456',   // or the endpoint row warns, which is its own test
		]);
		$this->setTestTime(1595663825 + 86400);   // the day after the fixture was built

		$tester = $this->runCommand(new Validate());

		$output = $tester->getDisplay();
		$this->assertStringNotContainsString('[fail]', $output);
		$this->assertStringNotContainsString('[warn]', $output);
		$this->assertStringContainsString('8.8.8.8 resolves to US', $output);
		$this->assertSame(0, $tester->getStatusCode());
	}

	public function test_validate_warns_when_nothing_would_be_blocked(): void
	{
		$this->mockMmdb();
		$this->setOptions([
			'geoblockDenied' => '',
			'geoblockApproved' => '',
			'geoblockModerateOthers' => false,
			'geoblockRejectEu' => false,
			'geoblockLicenseKey' => 'key_foo',
			'geoblockAccountId' => '123456',
		]);
		$this->setTestTime(1595663825 + 86400);

		$tester = $this->runCommand(new Validate());

		$this->assertSame(0, $tester->getStatusCode(), 'a fresh install is not a failed one');
		$this->assertStringContainsString('no registration is affected', $tester->getDisplay());
	}

	public function test_validate_warns_in_test_mode(): void
	{
		$this->mockMmdb();
		$this->setOptions([
			'geoblockTestMode' => true,
			'geoblockDenied' => 'CN',
			'geoblockLicenseKey' => 'key_foo',
			'geoblockAccountId' => '123456',
		]);
		$this->setTestTime(1595663825 + 86400);

		$tester = $this->runCommand(new Validate());

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertStringContainsString('canned result', $tester->getDisplay());
	}

	/**
	 * The endpoint row, which is the one check here that is about what will happen rather than what
	 * does. A forum with no account id downloads by the legacy URL, which works today, so this is a
	 * warning - and upgrading to 1.7.0 turns a clean --strict run into exit 2 on every forum that
	 * has not set one, which is intended and is the only way a monitor hears about it at all.
	 */
	public function test_validate_warns_while_the_forum_is_on_the_legacy_download_endpoint(): void
	{
		$this->mockMmdb();
		$this->setOptions([
			'geoblockDenied' => 'CN',
			'geoblockAutoUpdate' => true,
			'geoblockLicenseKey' => 'key_foo',
			'geoblockAccountId' => '',
		]);
		$this->setTestTime(1595663825 + 86400);

		$tester = $this->runCommand(new Validate());
		$output = $tester->getDisplay();

		$this->assertSame(0, $tester->getStatusCode(), 'the legacy endpoint still works, so it is not a failure');
		$this->assertStringContainsString('set the account id', $output);
		$this->assertSame(2, $this->runCommand(new Validate(), ['--strict' => true])->getStatusCode());
	}

	public function test_validate_reports_the_current_endpoint_once_an_account_id_is_set(): void
	{
		$this->mockMmdb();
		$this->setOptions([
			'geoblockDenied' => 'CN',
			'geoblockAutoUpdate' => true,
			'geoblockLicenseKey' => 'key_foo',
			'geoblockAccountId' => '123456',
		]);
		$this->setTestTime(1595663825 + 86400);

		$tester = $this->runCommand(new Validate());
		$output = $tester->getDisplay();

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertStringNotContainsString('[warn]', $output);
		$this->assertStringContainsString('authenticated with the account id', $output);
	}

	public function test_validate_says_nothing_about_the_endpoint_when_nothing_is_downloaded(): void
	{
		// No key and updates managed externally by something that is not this add-on: no download
		// happens here at all, so there is no endpoint to report and a row would only puzzle.
		$this->mockMmdb();
		$this->setOptions([
			'geoblockDenied' => 'CN',
			'geoblockAutoUpdate' => false,
			'geoblockLicenseKey' => '',
			'geoblockAccountId' => '',
		]);
		$this->setTestTime(1595663825 + 86400);

		$tester = $this->runCommand(new Validate());

		$this->assertSame(0, $tester->getStatusCode());
		$this->assertStringNotContainsString('endpoint', $tester->getDisplay());
	}

	public function test_validate_reports_the_endpoint_when_an_external_cron_runs_the_command(): void
	{
		// A key set with automatic updates off means geoblock:update-database is the external
		// mechanism, and it takes the same two endpoints as the weekly task would.
		$this->mockMmdb();
		$this->setOptions([
			'geoblockDenied' => 'CN',
			'geoblockAutoUpdate' => false,
			'geoblockLicenseKey' => 'key_foo',
			'geoblockAccountId' => '123456',
		]);
		$this->setTestTime(1595663825 + 86400);

		$tester = $this->runCommand(new Validate());

		$this->assertStringContainsString('authenticated with the account id', $tester->getDisplay());
	}

	public function test_config_reports_the_endpoint_and_never_the_account_id(): void
	{
		$this->setOptions([
			'geoblockLicenseKey' => 'super-secret-key-value',
			'geoblockAccountId' => '999999',
		]);

		$output = $this->runCommand(new Config())->getDisplay();

		$this->assertStringNotContainsString('999999', $output,
			'the account id is half a credential and this output gets pasted into tickets');
		$this->assertStringContainsString('current, authenticated', $output);
	}

	public function test_a_check_that_throws_does_not_end_the_run(): void
	{
		// No check may end the run: a validation that stops at its first exception hides the rest,
		// on the one occasion the whole list was wanted. Pointing the reader at a file that is not
		// a MaxMind database makes its constructor throw inside the database section.
		$this->fakesErrors();
		$this->mockMmdb();
		$this->setOptions(['geoblockDenied' => 'CN']);

		$geoblock = $this->app()->get('geoblock');
		$this->swap([$geoblock, 'database.canonical'], function ($c)
		{
			return __DIR__ . '/../mock/au-country.json';
		});

		$tester = $this->runCommand(new Validate());
		$output = $tester->getDisplay();

		$this->assertSame(1, $tester->getStatusCode());
		$this->assertStringContainsString('[fail]', $output);
		// the section AFTER the one that threw still reported
		$this->assertStringContainsString('blocking', $output);
	}

	// ------------------------------------------------------------

	/**
	 * Not run(): PHPUnit\Framework\TestCase::run() is final, so a helper by that name is a fatal
	 * at class load and takes the whole suite with it. Symfony's Command::run() is public and
	 * collides the same way, which is why the convention is to avoid the name entirely.
	 */
	/**
	 * @param array<string, mixed> $input
	 */
	private function runCommand(\Symfony\Component\Console\Command\Command $command, array $input = []): CommandTester
	{
		$tester = new CommandTester($command);
		$tester->execute($input);

		return $tester;
	}

	private function setRequiredOptions(string $licenseKey = '', string $path = ''): void
	{
		$this->setOptions([
			'geoblockLicenseKey' => $licenseKey,
			'geoblockDatabasePath' => $path,
		]);
	}

	private function mockMmdb(): void
	{
		$mockPath = __DIR__ . '/../mock';
		$geoblock = $this->app()->get('geoblock');

		$this->swap([$geoblock, 'database.canonical'], function ($c) use ($mockPath)
		{
			return "{$mockPath}/country.mmdb";
		});

		$mockAdapter = FsMounts::getLocalAdapter($mockPath);
		$this->assertInstanceOf(AdapterInterface::class, $mockAdapter);
		$mockFs = new EventableFilesystem($mockAdapter, ['visibility' => AdapterInterface::VISIBILITY_PUBLIC]);
		$this->app()->fs()->mountFilesystem('mock', $mockFs);

		$this->swap([$geoblock, 'database.abstracted'], function ($c)
		{
			return 'mock://country.mmdb';
		});

		$this->setOptions([
			'geoblockDatabasePath' => 'path_foo',
		]);
	}
}
