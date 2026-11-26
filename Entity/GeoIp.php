<?php namespace Hampel\Geoblock\Entity;

use XF\Util\Ip;
use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

/**
 * COLUMNS
 * @property string $ip The dotted-quad form, through getIp(); stored as varbinary(16)
 * @property string $iso_code
 * @property string $name
 * @property bool $eu
 * @property int $lookup_date
 */
class GeoIp extends Entity
{
	/**
	 * @param string $ip Dotted-quad in, packed binary out
	 * @param-out string $ip
	 *
	 * @return bool
	 */
	protected function verifyIp(&$ip)
	{
		$binary = Ip::convertIpStringToBinary($ip);

		// false on failure, though core declares bool|string; an empty value fails later
		$ip = is_string($binary) ? $binary : '';

		return true;
	}

	public static function getStructure(Structure $structure)
	{
		$structure->table = 'xf_geoblock_cache';
		$structure->shortName = 'Hampel\Geoblock:GeoIp';
		$structure->primaryKey = 'ip';
		$structure->columns = [
			'ip' => ['type' => self::BINARY, 'maxLength' => 16, 'required' => true],
			'iso_code' => ['type' => self::STR, 'maxLength' => 2, 'required' => true],
			'name' => ['type' => self::STR, 'maxLength' => 64, 'required' => true],
			'eu' => ['type' => self::BOOL, 'default' => false],
			'lookup_date' => ['type' => self::UINT, 'default' => \XF::$time]
		];
		$structure->getters = ['ip' => true];
		$structure->relations = [];

		return $structure;
	}

	/**
	 * @return string
	 */
	public function getIp()
	{
		/** @var string $binary the column is varbinary(16), which getValue() does not know */
		$binary = $this->getValue('ip');
		$ip = Ip::convertIpBinaryToString($binary);

		// false on failure, though core declares bool|string
		return is_string($ip) ? $ip : '';
	}
}
