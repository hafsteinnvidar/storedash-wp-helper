<?php
/**
 * StoreDash_Helpers::get_client_ip() — the identity behind every per-IP rate
 * limit on the public routes (/recover-cart, /credit/claim, waitlist, enquiry,
 * opt-in, FBT).
 *
 * The rule these tests pin: a forwarded header is believed only after the
 * immediate peer (REMOTE_ADDR) is verified as a proxy entitled to set it.
 * A visitor who can pick their own "IP" can rotate through any per-IP limit,
 * so the forged-header cases matter as much as the proxy ones.
 *
 * Deliberately NOT pinned (helper audit 2026-12-07, CI-50, open decision):
 * Cloudflare in front of a local reverse proxy. There REMOTE_ADDR is private,
 * and the rightmost public X-Forwarded-For hop is the Cloudflare edge, so
 * today the edge address comes back and many visitors share one bucket.
 *
 * Runs in a child PHP process: the suite's StoreDash_Helpers is a stub.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/child-php-runner.php';

/**
 * @covers StoreDash_Helpers::get_client_ip
 */
class Client_Ip_ResolutionTest extends TestCase {

	use SD_Runs_Child_Php;

	const HARNESS = __DIR__ . '/fixtures/client-ip-harness.php';

	const VISITOR    = '85.220.1.2';
	const CF_EDGE_V4 = '162.158.90.10';
	const CF_EDGE_V6 = '2606:4700:10::1';

	private function resolve( array $cases, array $filters = array() ): array {
		return $this->run_child_php(
			self::HARNESS,
			array(
				'filters' => $filters,
				'cases'   => $cases,
			)
		);
	}

	public function test_direct_connection_uses_the_peer_address(): void {
		$result = $this->resolve(
			array(
				'direct'       => array( 'REMOTE_ADDR' => self::VISITOR ),
				'no peer'      => array(),
				'garbage peer' => array( 'REMOTE_ADDR' => 'not-an-ip' ),
			)
		);

		$this->assertSame( self::VISITOR, $result['direct'] );
		$this->assertSame( '', $result['no peer'] );
		$this->assertSame( '', $result['garbage peer'] );
	}

	public function test_a_verified_cloudflare_edge_is_believed(): void {
		$result = $this->resolve(
			array(
				'ipv4 edge' => array(
					'REMOTE_ADDR'           => self::CF_EDGE_V4,
					'HTTP_CF_CONNECTING_IP' => self::VISITOR,
					'HTTP_X_FORWARDED_FOR'  => self::VISITOR,
				),
				'ipv6 edge' => array(
					'REMOTE_ADDR'           => self::CF_EDGE_V6,
					'HTTP_CF_CONNECTING_IP' => '2a01:4f8::1',
				),
			)
		);

		$this->assertSame( self::VISITOR, $result['ipv4 edge'] );
		$this->assertSame( '2a01:4f8::1', $result['ipv6 edge'] );
	}

	public function test_forwarded_headers_from_an_unverified_peer_are_ignored(): void {
		$result = $this->resolve(
			array(
				// A bot connecting straight to the origin, inventing a new address per request.
				'forged cloudflare header' => array(
					'REMOTE_ADDR'           => '85.220.9.9',
					'HTTP_CF_CONNECTING_IP' => '1.2.3.4',
				),
				'forged x-forwarded-for'   => array(
					'REMOTE_ADDR'          => '85.220.9.9',
					'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
				),
				'forged x-real-ip'         => array(
					'REMOTE_ADDR'    => '85.220.9.9',
					'HTTP_X_REAL_IP' => '1.2.3.4',
				),
				// Same bot through a local load balancer: the balancer appends the real peer last.
				'forged, via local proxy'  => array(
					'REMOTE_ADDR'           => '10.0.0.5',
					'HTTP_CF_CONNECTING_IP' => '1.2.3.4',
					'HTTP_X_FORWARDED_FOR'  => '1.2.3.4, 85.220.9.9',
				),
			)
		);

		$this->assertSame( '85.220.9.9', $result['forged cloudflare header'] );
		$this->assertSame( '85.220.9.9', $result['forged x-forwarded-for'] );
		$this->assertSame( '85.220.9.9', $result['forged x-real-ip'] );
		$this->assertSame( '85.220.9.9', $result['forged, via local proxy'] );
	}

	public function test_a_local_reverse_proxy_yields_the_rightmost_public_hop(): void {
		$result = $this->resolve(
			array(
				'load balancer'        => array(
					'REMOTE_ADDR'          => '10.0.0.5',
					'HTTP_X_FORWARDED_FOR' => '6.6.6.6, ' . self::VISITOR,
				),
				'two local hops'       => array(
					'REMOTE_ADDR'          => '127.0.0.1',
					'HTTP_X_FORWARDED_FOR' => self::VISITOR . ', 172.18.0.2',
				),
				'x-real-ip only'       => array(
					'REMOTE_ADDR'    => '127.0.0.1',
					'HTTP_X_REAL_IP' => self::VISITOR,
				),
				'no forwarded headers' => array( 'REMOTE_ADDR' => '127.0.0.1' ),
				'only private hops'    => array(
					'REMOTE_ADDR'          => '127.0.0.1',
					'HTTP_X_FORWARDED_FOR' => '192.168.1.4, 172.18.0.2',
				),
			)
		);

		$this->assertSame( self::VISITOR, $result['load balancer'] );
		$this->assertSame( self::VISITOR, $result['two local hops'] );
		$this->assertSame( self::VISITOR, $result['x-real-ip only'] );
		$this->assertSame( '127.0.0.1', $result['no forwarded headers'] );
		$this->assertSame( '127.0.0.1', $result['only private hops'] );
	}

	public function test_extra_trusted_ranges_extend_the_cloudflare_list(): void {
		$case = array(
			'own cdn' => array(
				'REMOTE_ADDR'           => '203.0.113.7',
				'HTTP_CF_CONNECTING_IP' => self::VISITOR,
			),
		);

		$default = $this->resolve( $case );
		$this->assertSame( '203.0.113.7', $default['own cdn'], 'an unlisted peer is not believed by default' );

		$extended = $this->resolve( $case, array( 'storedash_trusted_proxy_ranges' => array( '203.0.113.0/24' ) ) );
		$this->assertSame( self::VISITOR, $extended['own cdn'] );
	}

	public function test_the_manual_override_trusts_headers_only_when_a_site_opts_in(): void {
		$case = array(
			'opted in' => array(
				'REMOTE_ADDR'           => '85.220.9.9',
				'HTTP_CF_CONNECTING_IP' => '1.2.3.4',
			),
		);

		$result = $this->resolve( $case, array( 'storedash_trust_proxy_headers' => true ) );
		$this->assertSame( '1.2.3.4', $result['opted in'] );
	}
}
