<?php namespace Tests\Unit;

use Hampel\Geoblock\Check\HealthCheck;
use Hampel\Geoblock\Listener;
use League\Flysystem\AdapterInterface;
use League\Flysystem\EventableFilesystem\EventableFilesystem;
use Tests\TestCase;
use XF\FsMounts;

/**
 * The checks declared to the Admin API, which go stale silently: a check added to HealthCheck and
 * not to the declaration runs on the command line and never over the API, and a declared method
 * that has gone fails every API call. Nothing else reports either.
 *
 * Nothing here needs the Admin API installed. The declaration is an array, and the contract that
 * add-on enforces - its Check/Validators.php - is asserted here rather than borrowed from it.
 */
class ValidateDeclarationTest extends TestCase
{
	/** Checks with nothing to say in some state return no rows, which the API reports as skipped. */
	private const MAY_BE_EMPTY = ['endpoint', 'age', 'lookup'];

	public function test_it_declares_checks_for_this_add_on_and_nothing_else(): void
	{
		$validators = $this->validators();

		$this->assertSame(['Hampel/Geoblock'], array_keys($validators));
		$this->assertSame(HealthCheck::class, $validators['Hampel/Geoblock']['class']);
	}

	public function test_every_check_is_declared_and_every_declaration_is_a_check(): void
	{
		$declared = $this->validators()['Hampel/Geoblock']['checks'];

		$this->assertEqualsCanonicalizing($this->checkMethods(), array_column($declared, 'method'));
	}

	/**
	 * The command is the other caller, and a check it does not render is one the API reports and
	 * nobody at a shell sees. Read from the source because the calls are callables, not names.
	 */
	public function test_the_validate_command_renders_every_check(): void
	{
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/Cli/Command/Validate.php');

		foreach ($this->checkMethods() as $method)
		{
			$this->assertStringContainsString("[\$checks, '$method']", $source, "geoblock:validate does not render $method()");
		}
	}

	/**
	 * The Admin API refuses an id or a label outside these, and the id and label are the only text
	 * it returns. The label is counted in bytes, as the endpoint counts it. Every check is marked
	 * safe: none writes, sends or reaches MaxMind.
	 */
	public function test_every_declared_check_meets_the_admin_api_contract(): void
	{
		foreach ($this->validators()['Hampel/Geoblock']['checks'] as $id => $check)
		{
			$this->assertMatchesRegularExpression('/^[a-z0-9_]{1,50}$/', (string) $id);
			$this->assertIsString($check['label']);
			$this->assertNotSame('', $check['label']);
			$this->assertLessThanOrEqual(100, strlen($check['label']), "label of $id, in bytes");
			$this->assertTrue($check['api'] ?? false, "$id is not marked safe to run over the API");
		}
	}

	public function test_every_check_returns_rows_with_a_database(): void
	{
		$this->mockMmdb();
		$this->setOptions([
			'geoblockDenied' => 'CN',
			'geoblockLicenseKey' => 'key_foo',
			'geoblockAccountId' => '123456',
		]);

		$this->assertRowsWellFormed(false);
	}

	/**
	 * The other state: no database and no key, where the endpoint, the age and the lookup have
	 * nothing to say and return no rows rather than inventing a skip the command would print.
	 */
	public function test_every_check_returns_rows_without_a_database(): void
	{
		$this->setOptions([
			'geoblockLicenseKey' => '',
			'geoblockDatabasePath' => '',
		]);

		$this->assertRowsWellFormed(true);
	}

	// ------------------------------------------------------------

	private function assertRowsWellFormed(bool $allowEmpty): void
	{
		$checks = new HealthCheck(\XF::app());
		$outcomes = [HealthCheck::OK, HealthCheck::WARN, HealthCheck::FAIL, HealthCheck::SKIP];

		foreach ($this->checkMethods() as $method)
		{
			$rows = $checks->$method();

			$this->assertIsArray($rows, $method);
			if (!$allowEmpty || !in_array($method, self::MAY_BE_EMPTY, true))
			{
				$this->assertNotEmpty($rows, "$method() returned no rows");
			}
			$this->assertSame(array_values($rows), $rows, "$method() did not return a list");

			foreach ($rows as $row)
			{
				$this->assertIsArray($row, $method);
				$this->assertCount(3, $row, $method);
				$this->assertSame(array_values($row), $row, "$method() returned a keyed row");
				$this->assertContains($row[0], $outcomes, $method);
				$this->assertIsString($row[1], $method);
				$this->assertIsString($row[2], $method);
			}
		}
	}

	/**
	 * @return array<string, array{class: class-string, checks: array<string, array{label: string, method: string, api?: bool}>}>
	 */
	private function validators(): array
	{
		$validators = [];
		Listener::adminApiValidate($validators);

		return $validators;
	}

	/**
	 * @return string[] The public methods HealthCheck declares itself, constructor aside
	 */
	private function checkMethods(): array
	{
		$methods = array_filter(
			(new \ReflectionClass(HealthCheck::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
			function (\ReflectionMethod $m) { return $m->class === HealthCheck::class && !$m->isConstructor(); }
		);

		$names = array_column($methods, 'name');
		$this->assertNotEmpty($names, 'no checks found, which would let every assertion pass against nothing');

		return $names;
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
		$mockFs = new EventableFilesystem($mockAdapter,
			['visibility' => AdapterInterface::VISIBILITY_PUBLIC]);
		$this->app()->fs()->mountFilesystem('mock', $mockFs);

		$this->swap([$geoblock, 'database.abstracted'], function ($c)
		{
			return 'mock://country.mmdb';
		});

		$this->setOptions(['geoblockDatabasePath' => 'path_foo']);
	}
}
