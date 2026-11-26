<?php namespace Tests\Unit;

use GeoIp2\Database\Reader;
use GeoIp2\Exception\GeoIp2Exception;
use Hampel\Geoblock\IpGeo;
use Hampel\Geoblock\Maxmind\DatabaseExtractor;
use Hampel\Geoblock\SubContainer\Maxmind;
use League\Flysystem\AdapterInterface;
use League\Flysystem\EventableFilesystem\EventableFilesystem;
use Tests\TestCase;
use XF\FsMounts;

class SubcontainerTest extends TestCase
{
	/** @var Maxmind */
	protected $geoblock;

	protected function setUp() : void
	{
		parent::setUp();

		$this->geoblock = $this->app()->container('geoblock');
	}

	// ------------------------------------------------

	public function test_initialisation(): void
	{
		$this->mockMmdb();

		$this->assertInstanceOf(Reader::class, $this->geoblock->maxmind());
	}

	public function test_not_configured(): void
	{
		$this->setRequiredOptions(); // no credentials

		$this->assertFalse($this->geoblock->isConfigured());
	}

	public function test_configured_but_database_not_present(): void
	{
		// swap to a memory database which won't have anything in it
		$this->swapFs('internal-data');

		$this->setRequiredOptions('key_foo', 'path_foo');

		$this->assertFalse($this->geoblock->isConfigured());
	}

	public function test_configured_and_database_present(): void
	{
		$this->mockMmdb();

		$this->setRequiredOptions('key_foo', 'path_foo');

		$this->assertTrue($this->geoblock->isConfigured());
	}

	public function test_configured_with_a_database_and_no_license_key(): void
	{
		// The license key is what DOWNLOADS the database; it is not what makes a lookup possible.
		// A forum holding a database by any other means - an external cron running
		// geoblock:update-database, rsync, a shared mount - must still answer lookups. Until 1.5.0
		// it did not: isConfigured() required the key, so no key meant no spam provider registered
		// and no lookup reaching the reader, with nothing reporting it. Restoring that condition
		// has to fail here.
		$this->mockMmdb();

		$this->setRequiredOptions('', 'path_foo');

		$this->assertTrue($this->geoblock->isConfigured());
	}

	public function test_not_configured_with_a_license_key_and_no_database(): void
	{
		// The other direction, and it must not move: a key on its own buys nothing, because there
		// is nothing to read.
		$this->swapFs('internal-data');

		$this->setRequiredOptions('key_foo', 'path_foo');

		$this->assertFalse($this->geoblock->isConfigured());
	}

	public function test_getIpGeo_returns_correct_values_with_testmode_enabled(): void
	{
		$this->setTestMode();

		$geo = $this->geoblock->getIpGeo('');

		$this->assertInstanceOf(IpGeo::class, $geo);
		$this->assertEquals('10.0.0.1', $geo->getIp());
		$this->assertEquals('XX', $geo->getIsoCode());
		$this->assertEquals('Test Mode', $geo->getName());
		$this->assertEquals(false, $geo->isInEu());
	}

	public function test_getIpGeo_returns_private_or_reserved_ip(): void
	{
		$this->setTestMode(false);

		$ip = '10.0.0.1';
		$ipGeo = new IpGeo($ip, '??', 'foo');

		$this->mockRepository('Hampel\Geoblock:GeoIp', function ($mock) use ($ip, $ipGeo) {
			$mock->expects('checkPrivateOrReserved')->withNoArgs()->with($ip)->andReturn($ipGeo);
			$mock->expects('getFromCache')->withNoArgs()->never();
			$mock->expects('getFromDb')->withNoArgs()->never();
		});

		/** @var IpGeo $geo */
		$geo = $this->geoblock->getIpGeo($ip);

		$this->assertInstanceOf(IpGeo::class, $geo);
		$this->assertEquals($ip, $geo->getIp());
		$this->assertEquals('??', $geo->getIsoCode());
		$this->assertEquals('foo', $geo->getName());
	}

	public function test_getIpGeo_fetches_from_cache(): void
	{
		$this->setTestMode(false);

		$ip = '1.1.1.1';
		$ipGeo = new IpGeo($ip, 'XX', 'foo');

		$this->mockRepository('Hampel\Geoblock:GeoIp', function ($mock) use ($ip, $ipGeo) {
			$mock->expects('checkPrivateOrReserved')->withNoArgs()->with($ip)->andReturn(null);
			$mock->expects('getFromCache')->withNoArgs()->with($ip)->andReturn($ipGeo);
			$mock->expects('getFromDb')->withNoArgs()->never();
		});

		/** @var IpGeo $geo */
		$geo = $this->geoblock->getIpGeo($ip);

		$this->assertInstanceOf(IpGeo::class, $geo);
		$this->assertEquals($ip, $geo->getIp());
		$this->assertEquals('XX', $geo->getIsoCode());
		$this->assertEquals('foo', $geo->getName());
	}

	public function test_getIpGeo_fetches_from_db_but_fails_unconfigured(): void
	{
		$this->setTestMode(false);
		$this->setRequiredOptions();

		$ip = '1.1.1.1';

		$this->mockRepository('Hampel\Geoblock:GeoIp', function ($mock) use ($ip) {
			$mock->expects('checkPrivateOrReserved')->withNoArgs()->with($ip)->andReturn(null);
			$mock->expects('getFromCache')->withNoArgs()->with($ip)->andReturn(null);
			$mock->expects('getFromDb')->withNoArgs()->with($ip)->andReturn(null);
			$mock->expects('updateCache')->withNoArgs()->never();
		});

		$geo = $this->geoblock->getIpGeo($ip);

		$this->assertNull($geo);
	}

	public function test_getIpGeo_fetches_from_db(): void
	{
		$this->setTestMode(false);

		$ip = '1.1.1.1';
		$ipGeo = new IpGeo($ip, 'XX', 'foo');

		$this->mockRepository('Hampel\Geoblock:GeoIp', function ($mock) use ($ip, $ipGeo) {
			$mock->expects('checkPrivateOrReserved')->withNoArgs()->with($ip)->andReturn(null);
			$mock->expects('getFromCache')->withNoArgs()->with($ip)->andReturn(null);
			$mock->expects('getFromDb')->withNoArgs()->with($ip)->andReturn($ipGeo);
			$mock->expects('updateCache')->withNoArgs()->with($ipGeo);
		});

		/** @var IpGeo $geo */
		$geo = $this->geoblock->getIpGeo($ip);

		$this->assertInstanceOf(IpGeo::class, $geo);
		$this->assertEquals($ip, $geo->getIp());
		$this->assertEquals('XX', $geo->getIsoCode());
		$this->assertEquals('foo', $geo->getName());
	}

	public function test_getIpGeo_returns_null_when_not_configured(): void
	{
		$this->setTestMode(false);
		$this->setRequiredOptions();

		$ip = '1.1.1.1';

		$this->mockRepository('Hampel\Geoblock:GeoIp', function ($mock) use ($ip) {
			$mock->expects('checkPrivateOrReserved')->withNoArgs()->with($ip)->andReturn(null);
			$mock->expects('getFromCache')->withNoArgs()->never();
			$mock->expects('updateDb')->withNoArgs()->never();
			$mock->expects('updateCache')->withNoArgs()->never();
		});

		$geo = $this->geoblock->getIpGeo('1.1.1.1', true);

		$this->assertNull($geo);
	}

	public function test_getIpGeo_fetches_from_api_using_country(): void
	{
		$this->setTestMode(false);
		$this->setRequiredOptions('key_foo', 'path_foo');

		$this->mockMmdb();

		$ip = '8.8.8.8';

		$this->mockRepository('Hampel\Geoblock:GeoIp', function ($mock) use ($ip) {
			$mock->expects('checkPrivateOrReserved')->withNoArgs()->with($ip)->andReturn(null);
			$mock->shouldReceive('updateDb')->withArgs(function ($arg) {
				return $arg instanceof IpGeo;
			});
			$mock->shouldReceive('updateCache')->withArgs(function ($arg) {
				return $arg instanceof IpGeo;
			});
		});

		/** @var IpGeo $geo */
		$geo = $this->geoblock->getIpGeo($ip, true);

		$this->assertInstanceOf(IpGeo::class, $geo);
		$this->assertEquals('8.8.8.8', $geo->getIp());
		$this->assertEquals('US', $geo->getIsoCode());
		$this->assertEquals('United States', $geo->getName());
		$this->assertFalse($geo->isInEu());
	}

	public function test_getIpGeo_logs_error_from_api_call(): void
	{
		$this->fakesErrors();

		$this->setTestMode(false);
		$this->setRequiredOptions('key_foo', 'path_foo');

		$this->mockMmdb();

		$ip = '1.1.1.1';

		$this->mockRepository('Hampel\Geoblock:GeoIp', function ($mock) use ($ip) {
			$mock->expects('checkPrivateOrReserved')->withNoArgs()->with($ip)->andReturn(null);
		});

		$this->assertNull($this->geoblock->getIpGeo($ip, true));

		$this->assertExceptionLogged(GeoIp2Exception::class);
	}

	// ------------------------------------------------------------

	// ------------------------------------------------ which download endpoint

	public function test_the_legacy_endpoint_is_used_when_no_account_id_is_set(): void
	{
		$this->setRequiredOptions('key_foo', 'path_foo');
		$this->setOption('geoblockAccountId', '');

		$this->assertFalse($this->geoblock->usesAuthenticatedDownload());
	}

	public function test_an_account_id_selects_the_authenticated_endpoint(): void
	{
		$this->setRequiredOptions('key_foo', 'path_foo');
		$this->setOption('geoblockAccountId', '123456');

		$this->assertTrue($this->geoblock->usesAuthenticatedDownload());
	}

	public function test_a_whitespace_account_id_is_not_an_account_id(): void
	{
		// The one option whose value is pasted out of another website, so the one where a stray
		// space would otherwise read as set and authenticate as nothing.
		$this->setRequiredOptions('key_foo', 'path_foo');
		$this->setOption('geoblockAccountId', '  ');

		$this->assertFalse($this->geoblock->usesAuthenticatedDownload());
	}

	/**
	 * The wiring, which would fail silently: the extractor defaults the account id to an empty
	 * string, so a subcontainer that stopped passing it would quietly download by the legacy URL
	 * on every forum that had configured its way off it.
	 */
	public function test_updateDatabase_hands_both_credentials_to_the_extractor(): void
	{
		$this->setRequiredOptions('key_foo', 'path_foo');
		$this->setOption('geoblockAccountId', '123456');

		$extractor = $this->createMock(DatabaseExtractor::class);
		$extractor->expects($this->once())
			->method('updateDatabase')
			->with('key_foo', 'internal-data://path_foo', '123456')
			->willReturn(true);

		$this->swap([$this->geoblock, 'extractor'], function ($c) use ($extractor)
		{
			return $extractor;
		});

		$this->assertTrue($this->geoblock->updateDatabase());
	}

	// ------------------------------------------------

	protected function setTestMode(bool $enabled = true): void
	{
		$this->setOption('geoblockTestMode', $enabled);
	}

	protected function setRequiredOptions(string $licenseKey = '', string $path = ''): void
	{
		$this->setOption('geoblockLicenseKey', $licenseKey);
		$this->setOption('geoblockDatabasePath', $path);
	}

	protected function mockMmdb(): void
	{
		$mockPath = __DIR__ . '/../mock';

		$this->swap([$this->geoblock, 'database.canonical'], function ($c) use ($mockPath) {
			return "{$mockPath}/country.mmdb";
		});

		$mockAdapter = FsMounts::getLocalAdapter($mockPath);
		$this->assertInstanceOf(AdapterInterface::class, $mockAdapter);
		$mockFs = new EventableFilesystem($mockAdapter, ['visibility' => AdapterInterface::VISIBILITY_PUBLIC]);
		$this->app()->fs()->mountFilesystem('mock', $mockFs);

		$this->swap([$this->geoblock, 'database.abstracted'], function ($c) {
			return "mock://country.mmdb";
		});

		$this->setOptions([
			'geoblockLicenseKey' => 'key_foo',
			'geoblockDatabasePath' => 'path_foo',
		]);
	}
}
