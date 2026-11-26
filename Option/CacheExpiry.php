<?php namespace Hampel\Geoblock\Option;

use XF\Option\AbstractOption;

class CacheExpiry extends AbstractOption
{
	/**
	 * @return int Days
	 */
	public static function get()
	{
		return (int) \XF::options()->geoblockCacheExpiry;
	}
}
