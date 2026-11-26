<?php namespace Tests\Feature;

use League\Flysystem\AdapterInterface;
use League\Flysystem\EventableFilesystem\EventableFilesystem;
use Tests\TestCase;
use XF\FsMounts;

/**
 * The two ACP pages this add-on adds to XF\Admin\Controller\Tools, dispatched through the real
 * route so the class extension, preDispatch() and the option permission are all on the path.
 *
 * GET only, and nothing is written: the update page reads the database's metadata, from the mock
 * .mmdb, and downloads nothing; the test page renders its two empty forms. Their POSTs are out of
 * scope - one downloads from MaxMind and the other performs a lookup, which writes to the cache.
 */
class AdminPagesTest extends TestCase
{
	private const UPDATE = 'tools/hampel-geoblock-update-maxmind';

	private const TEST = 'tools/hampel-geoblock-test';

	protected function setUp(): void
	{
		parent::setUp();

		// a template error is otherwise written to the forum's real error log
		$this->fakesErrors();
	}

	public function test_update_page_shows_the_database_it_has(): void
	{
		$this->mockMmdb();
		$this->actingAsAdministrator(['option' => true]);

		$html = $this->renderReply($this->dispatch(self::UPDATE, 'admin'));

		$this->assertNoTemplateErrors();
		$this->assertSame('Update Maxmind GeoLite2 database', $this->pageParam('pageTitle'));
		$this->assertSee($html, 'name="maxmindDescription"', false);
		$this->assertSee($html, 'GeoIP2-Country mock database for unit testing');   // read from the file
		$this->assertNoUnresolvedPhrases($html, 'geoblock_');
	}

	public function test_update_page_renders_without_a_database(): void
	{
		// the first visit on a fresh install, before anything has been downloaded
		$this->setOptions(['geoblockDatabasePath' => '']);
		$this->actingAsAdministrator(['option' => true]);

		$html = $this->renderReply($this->dispatch(self::UPDATE, 'admin'));

		$this->assertNoTemplateErrors();
		$this->assertNoUnresolvedPhrases($html, 'geoblock_');
	}

	public function test_test_page_shows_both_diagnostics(): void
	{
		$this->actingAsAdministrator(['option' => true]);

		$html = $this->renderReply($this->dispatch(self::TEST, 'admin'));

		$this->assertNoTemplateErrors();
		$this->assertSame('Test Geoblock', $this->pageParam('pageTitle'));
		$this->assertSee($html, 'name="options[ip]"', false);
		$this->assertSee($html, 'name="options[isocode]"', false);
		$this->assertNoUnresolvedPhrases($html, 'geoblock_');
	}

	/**
	 * The control for the tests above: the pages they rendered are the ones behind the permission.
	 */
	public function test_both_pages_are_refused_without_the_option_admin_permission(): void
	{
		$this->actingAsAdministrator([]);

		$this->assertReplyIsError($this->dispatch(self::UPDATE, 'admin'), 403);
		$this->assertReplyIsError($this->dispatch(self::TEST, 'admin'), 403);
	}

	// ------------------------------------------------------------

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

		$this->setOptions(['geoblockDatabasePath' => 'path_foo']);
	}
}
