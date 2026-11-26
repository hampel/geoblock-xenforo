<?php namespace Hampel\Geoblock\Option;

class Helper
{
	/**
	 * @param string $string Rewritten in place as an upper-cased, sorted, comma-separated list
	 *
	 * @return void
	 */
	public static function sortStringList(&$string)
	{
		$values = preg_split('/[\s,]+/', $string, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		array_walk($values, function(&$item, $key) {
			$item = strtoupper($item);
		});
		sort($values);
		$string = implode(', ', $values);
	}

	/**
	 * @param string $string
	 *
	 * @return string[]
	 */
	public static function stringListToArray($string)
	{
		if (empty(trim($string))) return [];

		return array_map('trim', explode(',', $string));
	}
}
