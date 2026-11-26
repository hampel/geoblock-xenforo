<?php namespace Tests;

use Hampel\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * @var string $rootDir path to your XenForo root directory, relative to the addon path
     *
     * Set $rootDir to '../../../..' if you use a vendor in your addon id (ie <Vendor/AddonId>)
     * Otherwise, set this to '../../..' for no vendor
     *
     * No trailing slash!
     */
    protected $rootDir = '../../../..';

    /**
     * @var string[] $addonsToLoad an array of XenForo addon ids to load
     *
     * Specifying an array of addon ids will cause only those addons to be loaded - useful for isolating your addon for
     * testing purposes
     *
     * Leave empty to load all addons
     */
    protected $addonsToLoad = ['Hampel/Geoblock'];

	/**
	 * Helper function to load mock data from a file (eg json)
	 * To use, create a "mock" folder relative to the tests folder, eg:
	 * 'src/addons/MyVendor/MyAddon/tests/mock'
	 *
	 * A file that cannot be read fails the test here, rather than as a confusing assertion on false.
	 */
	protected function getMockData(string $file): string
	{
		return $this->readable(file_get_contents(__DIR__ . '/mock/' . $file), $file);
	}

	/**
	 * A JSON fixture decoded to an array, failing the test if it is not one.
	 *
	 * @return array<string, mixed>
	 */
	protected function getMockJson(string $file): array
	{
		$data = json_decode($this->getMockData($file), true);
		$this->assertIsArray($data, "{$file} is not a JSON object");

		/** @var array<string, mixed> $data */
		return $data;
	}

	/**
	 * What file_get_contents(), file() and the filesystem's read() return, with their false on
	 * failure turned into a failed assertion naming what could not be read.
	 *
	 * @template T of string|array<int, string>
	 *
	 * @param T|false $contents
	 *
	 * @return T
	 */
	protected function readable($contents, string $what)
	{
		$this->assertNotFalse($contents, "could not read {$what}");

		return $contents;
	}
}
