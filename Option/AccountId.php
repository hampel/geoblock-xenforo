<?php namespace Hampel\Geoblock\Option;

use XF\Option\AbstractOption;

class AccountId extends AbstractOption
{
	/**
	 * Trimmed, because this is the one option whose value is pasted out of another website's
	 * account page and a stray space would authenticate as nothing while reading as set.
	 *
	 * @return string
	 */
	public static function get()
	{
		return trim((string) \XF::options()->geoblockAccountId);
	}
}
