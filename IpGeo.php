<?php namespace Hampel\Geoblock;

class IpGeo
{
	/** @var string */
	protected $ip;
	/** @var string */
	protected $iso_code;
	/** @var string */
	protected $name;
	/** @var bool|null */
	protected $eu = false;

	/**
	 * @param string $ip
	 * @param string $iso_code
	 * @param string|\XF\Phrase|null $name Null, from a record without one, becomes ''
	 * @param bool|null $eu Null where the record does not say
	 */
	public function __construct($ip, $iso_code, $name, $eu = false)
	{
		$this->ip = $ip;
		$this->iso_code = $iso_code ? strtoupper($iso_code) : $iso_code;
		$this->name = strval($name);
		$this->eu = $eu;
	}

	/**
	 * @param Entity\GeoIp $geo
	 *
	 * @return IpGeo
	 */
	public static function newFromEntity(\Hampel\Geoblock\Entity\GeoIp $geo)
	{
		return new self(
			$geo->ip,
			$geo->iso_code,
			$geo->name,
			$geo->eu
		);
	}

	/**
	 * @param \GeoIp2\Model\Country $geo
	 *
	 * @return IpGeo
	 */
	public static function newFromModel(\GeoIp2\Model\Country $geo)
	{
		if (isset($geo->country->isoCode))
		{
			return new self(
				$geo->traits->ipAddress,
				$geo->country->isoCode,
				$geo->country->name,
				$geo->country->isInEuropeanUnion
			);
		}

		if (isset($geo->registeredCountry->isoCode))
		{
			return new self(
				$geo->traits->ipAddress,
				$geo->registeredCountry->isoCode,
				$geo->registeredCountry->name,
				$geo->registeredCountry->isInEuropeanUnion
			);
		}

		if (isset($geo->continent->code))
		{
			return new self(
				$geo->traits->ipAddress,
				'01',
				"Anonymous Proxy ({$geo->continent->name})",
				null
			);
		}

		return new self(
			$geo->traits->ipAddress,
			'00',
			'Other Country',
			null
		);
	}

	/**
	 * @param array{ip?: string, iso_code?: string, name?: string, eu?: bool|null} $geo
	 *
	 * @return IpGeo|null
	 */
	public static function newFromArray(array $geo)
	{
		if (!isset($geo['ip']) || !isset($geo['iso_code']) || !isset($geo['name'])) return null;
		if (!isset($geo['eu'])) $geo['eu'] = null;

		return new self(
			$geo['ip'],
			$geo['iso_code'],
			$geo['name'],
			$geo['eu']
		);
	}

	/**
	 * @return string
	 */
	public function getIp()
	{
		return $this->ip;
	}
	/**
	 * @return string
	 */
	public function getIsoCode()
	{
		return $this->iso_code;
	}
	/**
	 * @return string
	 */
	public function getName()
	{
		return $this->name;
	}

	/**
	 * @return bool|null
	 */
	public function getEu()
	{
		return $this->eu;
	}

	/**
	 * @return bool
	 */
	public function isInEu()
	{
		return $this->eu ? true : false;
	}

	/**
	 * @return array{ip: string, iso_code: string, name: string, eu: bool|null}
	 */
	public function toArray()
	{
		return [
			'ip' => $this->ip,
			'iso_code' => $this->iso_code,
			'name' => $this->name,
			'eu' => $this->eu
		];
	}
}
