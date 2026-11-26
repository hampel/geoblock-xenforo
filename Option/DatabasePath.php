<?php namespace Hampel\Geoblock\Option;

use XF\Option\AbstractOption;
use XF\Util\File;

class DatabasePath extends AbstractOption
{
	/**
	 * @return string Relative to internal_data
	 */
	public static function get()
	{
		return (string) \XF::options()->geoblockDatabasePath;
	}

	/**
	 * @return string|null Null when no path is set
	 */
	public static function getCanonicalPath()
	{
		$path = self::get();
		if (empty($path)) return null;

		/** @var string $internalData */
		$internalData = \XF::config('internalDataPath');

		$canonical = File::canonicalizePath(sprintf("%s/%s", $internalData, $path));

		return is_string($canonical) ? $canonical : null;
	}

	/**
	 * @return string|null Null when no path is set
	 */
	public static function getAbstractedPath()
	{
		$path = self::get();
		if (empty($path)) return null;

		return sprintf("internal-data://%s", $path);
	}
}
