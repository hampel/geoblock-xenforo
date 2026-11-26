<?php namespace Tests\Unit;

use Hampel\Geoblock\IpGeo;
use Hampel\Geoblock\Spam\Checker\Geoblock;
use Hampel\Geoblock\SubContainer\Maxmind;
use Mockery as m;
use Tests\TestCase;
use XF\Entity\User;
use XF\Spam\AbstractChecker;

class SpamCheckerTest extends TestCase
{
	protected string $ip;

	/** @var Maxmind&\Mockery\MockInterface */
	protected $api;

	/** @var AbstractChecker&\Mockery\MockInterface */
	protected $checker;

	/** @var \Hampel\Geoblock\Spam\Checker\Geoblock */
	protected $provider;

	protected function setUp() : void
	{
		parent::setUp();

		$this->ip = '10.0.0.1';

		$this->api = $this->mockApi();

		$this->checker = m::mock(AbstractChecker::class);

		$this->provider = new Geoblock($this->checker, $this->app());

		$this->mockRequest(function ($mock) {
			$mock->expects('getIp')->with(true)->once()->andReturns($this->ip);
		});
	}

	public function test_getIpGeo_returns_null(): void
	{
		$this->expectIpGeo($this->ip, null);

		$this->checker->expects('logDecision')->with('Geoblock', 'allowed')->once();

		$this->provider->check($this->getUser());
	}

	public function test_IpGeo_in_approved_list(): void
	{
		$this->expectIpGeo($this->ip, $this->ipgeo());

		$this->setOption('geoblockApproved', 'XX');

		$this->checker->expects('logDecision')->with('Geoblock', 'allowed')->once();

		$this->provider->check($this->getUser());
	}

	public function test_IpGeo_in_approved_list_array(): void
	{
		$this->expectIpGeo($this->ip, $this->ipgeo());

		$this->setOption('geoblockApproved', 'WW, XX,YY,  ZZ');

		$this->checker->expects('logDecision')->with('Geoblock', 'allowed')->once();

		$this->provider->check($this->getUser());
	}

	public function test_IpGeo_denied_and_moderated(): void
	{
		$this->expectIpGeo($this->ip, $this->ipgeo());

		$this->setOptions([
			'geoblockApproved' => '',
			'geoblockDenied' => 'XX',
			'geoblockRejectDenied' => 0,
		]);

		$this->checker->expects('logDecision')->with('Geoblock', 'moderated')->once();
		$this->checker->expects('logDetail')->with('Geoblock', 'geoblock_registration_denied_list', [])->once();

		$this->provider->check($this->getUser());
	}

	public function test_IpGeo_denied_and_rejected(): void
	{
		$this->expectIpGeo($this->ip, $this->ipgeo());

		$this->setOptions([
			'geoblockApproved' => '',
			'geoblockDenied' => 'XX',
			'geoblockRejectDenied' => 1,
		]);

		$this->checker->expects('logDecision')->with('Geoblock', 'denied')->once();
		$this->checker->expects('logDetail')->with('Geoblock', 'geoblock_registration_denied_list', [])->once();

		$this->provider->check($this->getUser());
	}

	public function test_IpGeo_neither_allowed_nor_denied(): void
	{
		$this->expectIpGeo($this->ip, $this->ipgeo());

		$this->setOptions([
			'geoblockApproved' => '',
			'geoblockDenied' => '',
			'geoblockModerateOthers' => 0,
		]);

		$this->checker->expects('logDecision')->with('Geoblock', 'allowed')->once();

		$this->provider->check($this->getUser());
	}

	public function test_IpGeo_neither_allowed_nor_denied_moderate_others(): void
	{
		$this->expectIpGeo($this->ip, $this->ipgeo());

		$this->setOptions([
			'geoblockApproved' => '',
			'geoblockDenied' => '',
			'geoblockModerateOthers' => 1,
		]);

		$this->checker->expects('logDecision')->with('Geoblock', 'moderated')->once();
		$this->checker->expects('logDetail')->with('Geoblock', 'geoblock_registration_neither_allowed_nor_denied', [])->once();

		$this->provider->check($this->getUser());
	}

	// --------------------------------------------------------

	protected function expectIpGeo(string $ip, ?IpGeo $return): void
	{
		$this->api->expects('getIpGeo')
		          ->with($ip)
		          ->once()
		          ->andReturns($return);
	}

	/**
	 * @return Maxmind&\Mockery\MockInterface
	 */
	protected function mockApi()
	{
		return $this->mock('geoblock', Maxmind::class, function ($mock) {

		});
	}

	/**
	 * @return User&\Mockery\MockInterface
	 */
	protected function getUser()
	{
		return m::mock(User::class);
	}

	protected function ipgeo(): IpGeo
	{
		return new IpGeo($this->ip, 'XX', 'Foo');
	}
}
