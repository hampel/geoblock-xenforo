<?php namespace Tests\Unit;

use Psr\Http\Message\RequestInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Hampel\Geoblock\Maxmind\DatabaseExtractor;
use Tests\TestCase;

/**
 * Covers Maxmind\DatabaseExtractor - download the GeoLite2 archive, extract the .mmdb from
 * inside it, move that onto the abstracted filesystem, clean up.
 *
 * There are two download paths and they use different clients, so each test has to fake the right
 * one: the legacy license-key URL goes through XF\Http\Reader::getUntrusted(), which is
 * fakesHttp($responses, true), and the authenticated endpoint goes through the trusted
 * reader->get(), which is fakesHttp($responses). A test that fakes the other client makes a real
 * request to whatever its prefix names.
 *
 * Four things make this class awkward to test, and all four are worth knowing before changing it:
 *
 *  - getUntrusted() validates the URL against XenForo's SSRF rules *before* the http client is
 *    reached. Faking the client is necessary but not sufficient; setLegacyPrefix() points us at a
 *    host that passes validation. The authenticated path has no such check - the trade is recorded
 *    in downloadDatabase() - so setDownloadPrefix() is free to name anything.
 *
 *  - Both paths save to a file through Guzzle's `sink` option, so the fake has to honour it.
 *    fakesHttp() does; fakesHttpByUrl() does not, and silently writes nothing.
 *
 *  - The class extracts to a real path (XF\Util\File::getTempDir()) and then reads it back
 *    through the abstracted filesystem (internal-data://). Those are the same directory only
 *    while internal-data is the real filesystem, so swapFs('internal-data') breaks it. These
 *    tests therefore use the real filesystem and clean up after themselves.
 *
 *  - The redirect test below leans on the fake being a real Guzzle handler stack.
 *    HandlerStack::create() installs RedirectMiddleware, and the framework pushes its history
 *    middleware inside that, so a followed redirect is recorded as a second request. Without that
 *    ordering there would be no way to assert on the headers of the second hop.
 */
class DatabaseExtractorTest extends TestCase
{
	/** @var DatabaseExtractor */
	protected $extractor;

	/** namespaced so tearDown can remove it without touching anything else */
	protected string $dest = 'internal-data://geoblock-test/country.mmdb';

	protected function setUp() : void
	{
		parent::setUp();

		$this->extractor = $this->app()->get('geoblock')->databaseExtractor();
		$this->extractor->setLegacyPrefix('http://example.com/geoip_download');
		$this->extractor->setDownloadPrefix('http://example.com/geoip/databases');
	}

	protected function tearDown() : void
	{
		$fs = $this->app()->fs();

		// unconditional: has() does not reliably report directories, so a guard here silently
		// skips the cleanup and leaks the destination into the next test
		$temp = $this->tempDir();

		foreach (['internal-data://geoblock-test', $temp] AS $dir)
		{
			try
			{
				$fs->deleteDir($dir);
			}
			catch (\Exception $e)
			{
			}
		}

		parent::tearDown();
	}

	// ------------------------------------------------ the request

	public function test_download_url_carries_the_edition_licence_key_and_suffix(): void
	{
		$this->fakesHttp([new Response(200, [], $this->archive())], true);

		$this->extractor->updateDatabase('key_foo', $this->dest);

		$this->assertHttpRequestSent(function ($request)
		{
			$url = (string) $request->getUri();

			return str_contains($url, 'edition_id=GeoLite2-Country')
				&& str_contains($url, 'license_key=key_foo')
				&& str_contains($url, 'suffix=tar.gz');
		});
	}

	public function test_makes_exactly_one_request(): void
	{
		$this->fakesHttp([new Response(200, [], $this->archive())], true);

		$this->extractor->updateDatabase('key_foo', $this->dest);

		$this->assertHttpRequestSentTimes(1);
	}

	/**
	 * The first download restores the phar wrapper XenForo unregisters, so the second finds it
	 * already registered - as it does when another add-on restored it first. Restoring it again is
	 * an E_NOTICE, which XenForo turns into an exception.
	 */
	public function test_a_second_download_in_one_process_still_extracts(): void
	{
		$this->fakesHttp([
			new Response(200, [], $this->archive()),
			new Response(200, [], $this->archive()),
		], true);

		$this->assertTrue($this->extractor->updateDatabase('key_foo', $this->dest));
		$this->assertTrue($this->extractor->updateDatabase('key_foo', $this->dest));
	}

	public function test_edition_and_suffix_setters_change_what_is_requested(): void
	{
		$this->fakesHttp([new Response(200, [], $this->archive())], true);

		$this->extractor->setEdition('GeoLite2-City');
		$this->extractor->updateDatabase('key_foo', $this->dest);

		$this->assertHttpRequestSent(function ($request)
		{
			return str_contains((string) $request->getUri(), 'edition_id=GeoLite2-City');
		});
	}

	// ------------------------------------------------ the happy path

	public function test_extracts_the_mmdb_and_moves_it_to_the_destination(): void
	{
		$this->fakesHttp([new Response(200, [], $this->archive())], true);

		$this->assertTrue($this->extractor->updateDatabase('key_foo', $this->dest));
		$this->assertTrue($this->app()->fs()->has($this->dest));
	}

	public function test_what_lands_is_the_database_not_the_archive(): void
	{
		$this->fakesHttp([new Response(200, [], $this->archive())], true);
		$this->extractor->updateDatabase('key_foo', $this->dest);

		$written = $this->readable($this->app()->fs()->read($this->dest), $this->dest);

		$this->assertNotEquals($this->archive(), $written, 'the compressed archive was stored verbatim');
		$this->assertStringContainsString('MaxMind.com', $written, 'expected mmdb metadata marker');
	}

	public function test_the_extracted_database_is_readable_by_the_maxmind_reader(): void
	{
		$this->fakesHttp([new Response(200, [], $this->archive())], true);
		$this->extractor->updateDatabase('key_foo', $this->dest);

		// prove the round trip produced a usable database, not just bytes of the right length
		$local = tempnam(sys_get_temp_dir(), 'mmdb');
		file_put_contents($local, $this->app()->fs()->read($this->dest));

		$reader = new \GeoIp2\Database\Reader($local);
		$this->assertEquals('US', $reader->country('8.8.8.8')->country->isoCode);

		$reader->close();
		@unlink($local);
	}

	public function test_replaces_an_existing_database(): void
	{
		$this->app()->fs()->put($this->dest, 'stale contents');

		$this->fakesHttp([new Response(200, [], $this->archive())], true);

		$this->assertTrue($this->extractor->updateDatabase('key_foo', $this->dest));
		$this->assertNotEquals('stale contents', $this->app()->fs()->read($this->dest));
	}

	public function test_cleans_up_the_temporary_extraction_directory(): void
	{
		$this->fakesHttp([new Response(200, [], $this->archive())], true);

		$this->extractor->updateDatabase('key_foo', $this->dest);

		$temp = $this->tempDir();

		$this->assertFalse($this->app()->fs()->has($temp), 'temporary directory was left behind');
	}

	// ------------------------------------------------ the authenticated endpoint

	public function test_an_account_id_sends_basic_auth_to_the_current_endpoint(): void
	{
		$this->fakesHttp([new Response(200, [], $this->archive())]);

		$this->assertTrue($this->extractor->updateDatabase('key_foo', $this->dest, '123456'));

		$this->assertHttpRequestSent(function ($request)
		{
			return (string) $request->getUri()
					=== 'http://example.com/geoip/databases/GeoLite2-Country/download?suffix=tar.gz'
				&& $request->getHeaderLine('Authorization') === 'Basic ' . base64_encode('123456:key_foo');
		});
	}

	/**
	 * The point of the whole migration: the key stops being in a URL, so it stops reaching
	 * MaxMind's access logs, our own transport error messages and anything in between.
	 */
	public function test_the_authenticated_url_never_carries_the_license_key(): void
	{
		$key = 'key_that_must_not_be_in_a_url';

		$this->fakesHttp([new Response(200, [], $this->archive())]);

		$this->extractor->updateDatabase($key, $this->dest, '123456');

		$urls = $this->requestedUrls();

		$this->assertStringContainsString('/geoip/databases/', $urls, 'no request reached the new endpoint');
		$this->assertStringNotContainsString($key, $urls);
	}

	/**
	 * The one thing about this migration that could have gone wrong silently. MaxMind answers an
	 * authenticated download with a 302 to a presigned storage URL on another host, and the
	 * credentials must not follow it there.
	 *
	 * Nothing in this add-on implements that. It is Guzzle's RedirectMiddleware, which runs on the
	 * trusted client and is disabled on the untrusted one, and this test exists because the design
	 * rests on it: it fails if the download is ever moved back to getUntrusted(), which follows
	 * redirects itself and re-requests with the options - credentials included - unchanged.
	 */
	public function test_credentials_do_not_follow_the_redirect_to_another_host(): void
	{
		$this->fakesHttp([
			new Response(302, ['Location' => 'http://files.example.net/presigned/GeoLite2-Country.tar.gz'], ''),
			new Response(200, [], $this->archive()),
		]);

		$this->assertTrue($this->extractor->updateDatabase('key_foo', $this->dest, '123456'));

		$requests = $this->httpRequests();

		$this->assertCount(2, $requests, 'the redirect was not followed, so nothing here was proved');
		$this->assertSame('Basic ' . base64_encode('123456:key_foo'),
			$requests[0]->getHeaderLine('Authorization'));
		$this->assertSame('', $requests[1]->getHeaderLine('Authorization'),
			'the credentials were sent on to the presigned URL');
	}

	public function test_the_extracted_database_still_lands_on_the_authenticated_path(): void
	{
		$this->fakesHttp([new Response(200, [], $this->archive())]);

		$this->assertTrue($this->extractor->updateDatabase('key_foo', $this->dest, '123456'));
		$this->assertStringContainsString('MaxMind.com', $this->readable($this->app()->fs()->read($this->dest), $this->dest));
	}

	// ------------------------------------------------ failure paths

	public function test_returns_false_when_the_response_is_not_an_archive(): void
	{
		$this->fakesErrors();
		$this->fakesHttp([new Response(200, [], 'this is not a tar.gz')], true);

		$this->assertFalse($this->extractor->updateDatabase('key_foo', $this->dest));
		$this->assertExceptionLogged(\UnexpectedValueException::class);
	}

	public function test_returns_false_when_the_archive_holds_no_mmdb(): void
	{
		$this->fakesErrors();
		$this->fakesHttp([new Response(200, [], $this->archiveWithoutDatabase())], true);

		$this->assertFalse($this->extractor->updateDatabase('key_foo', $this->dest));
		$this->assertFalse($this->app()->fs()->has($this->dest));
	}

	public function test_does_not_write_the_destination_when_the_download_fails(): void
	{
		$this->fakesErrors();
		$this->fakesHttp([new Response(500, [], '')], true);

		$this->extractor->updateDatabase('key_foo', $this->dest);

		$this->assertFalse($this->app()->fs()->has($this->dest));
	}

	/**
	 * The license key is a query parameter of the download URL, and Guzzle ends a transport
	 * failure's message with "for <the full URL>" - so without redaction a DNS failure, a refused
	 * connection, a timeout or an expired certificate writes the key verbatim into the server error
	 * log. Measured against XF's reader before this was written: the message really does carry the
	 * whole URL.
	 *
	 * Asserted on the logged message rather than on the return value, because the download failing
	 * is correct behaviour here and the defect was only ever in what got written down.
	 */
	public function test_the_license_key_is_never_written_to_the_error_log(): void
	{
		$key = 'key_that_must_not_be_logged';

		$failure = new ConnectException(
			'cURL error 60: SSL certificate problem (see https://curl.se/x) for '
				. "https://example.com/app/geoip_download?edition_id=GeoLite2-Country&license_key={$key}&suffix=tar.gz",
			new Request('GET', 'https://example.com/app/geoip_download')
		);

		// XF's reader walks the resolved addresses for an untrusted URL, so it may attempt the
		// request more than once; queue enough failures that the mock does not run dry.
		$this->fakesErrors();
		$this->fakesHttp([$failure, $failure, $failure, $failure], true);

		$this->extractor->updateDatabase($key, $this->dest);

		$logged = $this->loggedMessages();

		$this->assertStringNotContainsString($key, $logged,
			'the license key must not reach the server error log');
		$this->assertStringContainsString('license_key=***', $logged,
			'the rest of the URL is still worth logging, so the parameter should be redacted rather than dropped');
	}

	public function test_leaves_an_existing_database_alone_when_the_download_fails(): void
	{
		$this->app()->fs()->put($this->dest, 'good database');

		$this->fakesErrors();
		$this->fakesHttp([new Response(500, [], '')], true);

		$this->extractor->updateDatabase('key_foo', $this->dest);

		$this->assertEquals('good database', $this->app()->fs()->read($this->dest));
	}

	/**
	 * This documented the opposite until 1.7.0, and the opposite was true: the reader reports only
	 * transport failures through $error, so an HTTP error status counted as a successful download
	 * and the failure surfaced later as Phar being unable to read the error body. MaxMind answers a
	 * bad credential with an HTTP error, so that is the path a misconfigured forum actually takes,
	 * and what it logged named neither the status nor the reason.
	 *
	 * The reason is the whole of what an administrator needs, and a forum adding an account id now
	 * has two credentials to get wrong, so the status is read and the body quoted.
	 */
	public function test_an_http_error_status_is_a_download_failure_and_says_why(): void
	{
		$this->fakesErrors();
		$this->fakesHttp([new Response(401, [], 'Invalid license key')], true);

		$this->assertFalse($this->extractor->updateDatabase('key_foo', $this->dest));

		$logged = $this->loggedMessages();

		$this->assertStringContainsString('HTTP 401', $logged);
		$this->assertStringContainsString('Invalid license key', $logged,
			"MaxMind's own wording is the only thing that says which credential is wrong");
	}

	/**
	 * Anything can be between the forum and MaxMind - a proxy, a captive portal, a WAF - so the
	 * quoted body is guarded. A gzip stream begins \x1f\x8b, which is also what a 200 would carry,
	 * so this is the shape most likely to arrive.
	 */
	public function test_a_binary_error_body_is_not_quoted_into_the_error_log(): void
	{
		$this->fakesErrors();
		$this->fakesHttp([new Response(503, [], "\x1f\x8b\x08\x00 service unavailable")], true);

		$this->assertFalse($this->extractor->updateDatabase('key_foo', $this->dest));

		$logged = $this->loggedMessages();

		$this->assertStringContainsString('HTTP 503', $logged);
		$this->assertStringContainsString('no readable response body', $logged);
	}

	// ------------------------------------------------ fixtures

	/** every logged error message, flattened, because what was written down is the assertion */
	protected function loggedMessages(): string
	{
		$logged = '';

		foreach ($this->getErrors() AS $error)
		{
			// each entry is the array the error fake records, 'message' always among it
			$message = is_array($error) ? ($error['message'] ?? '') : '';
			$logged .= is_string($message) ? $message : '';
		}

		return $logged;
	}

	/** every URL requested in this test, flattened, so an assertion covers all of them at once */
	protected function requestedUrls(): string
	{
		$urls = array_map(function (RequestInterface $request)
		{
			return (string) $request->getUri();
		}, $this->httpRequests());

		return implode(' ', $urls);
	}

	protected function archive(): string
	{
		return $this->getMockData('GeoLite2-Country.tar.gz');
	}

	/** a well-formed archive with no .mmdb inside it */
	protected function archiveWithoutDatabase(): string
	{
		return $this->getMockData('GeoLite2-NoDatabase.tar.gz');
	}

	/** where the extractor unpacks, built as it builds it */
	protected function tempDir(): string
	{
		$format = $this->app()->config('tempDataPath');
		$this->assertIsString($format);

		return sprintf($format, 'internal-data://') . '/maxmind';
	}

	/**
	 * The faked client's requests, checked to be requests, since the framework returns a bare array.
	 *
	 * @return list<RequestInterface>
	 */
	protected function httpRequests(): array
	{
		$requests = array_values($this->getHttpRequests());
		$this->assertContainsOnlyInstancesOf(RequestInterface::class, $requests);

		/** @var list<RequestInterface> $requests */
		return $requests;
	}
}
