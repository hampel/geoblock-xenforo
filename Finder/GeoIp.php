<?php namespace Hampel\Geoblock\Finder;

use XF\Mvc\Entity\Finder;

/**
 * @extends Finder<\Hampel\Geoblock\Entity\GeoIp>
 */
class GeoIp extends Finder
{
	/**
	 * @param string $ip
	 *
	 * @return null|\Hampel\Geoblock\Entity\GeoIp
	 */
	public function getGeoIp($ip)
	{
		$ip = \XF\Util\Ip::convertIpStringToBinary($ip);
		if (!is_string($ip))
		{
			// false on failure, though core declares bool|string; this will fail later
			$ip = '';
		}

		$entity = $this->where('ip', $ip)->fetchOne();

		return $entity instanceof \Hampel\Geoblock\Entity\GeoIp ? $entity : null;
	}
}
