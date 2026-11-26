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

		return File::canonicalizePath(sprintf("%s/%s", \XF::config('internalDataPath'), $path));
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
