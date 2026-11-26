<?php namespace Hampel\Geoblock\Option;

use XF\Option\AbstractOption;

class Approved extends AbstractOption
{
	/**
	 * @param string $value
	 *
	 * @return bool
	 */
	public static function verifyOption(&$value, \XF\Entity\Option $option)
	{
		if (!empty($value))
		{
			Helper::sortStringList($value);
		}

		return true;
	}

	/**
	 * @return string[]
	 */
	public static function get()
	{
		return Helper::stringListToArray((string) \XF::options()->geoblockApproved);
	}

	/**
	 * @param string|null $isocode
	 *
	 * @return bool
	 */
	public static function inList($isocode)
	{
		return in_array($isocode, self::get());
	}
}
