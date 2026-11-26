<?php namespace Hampel\Geoblock\Option;

use XF\Option\AbstractOption;

class LicenseKey extends AbstractOption
{
	/**
	 * @return string
	 */
	public static function get()
	{
		return (string) \XF::options()->geoblockLicenseKey;
	}
}
