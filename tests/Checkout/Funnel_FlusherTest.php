<?php
/**
 * Funnel_Flusher: row / byte chunking, signing, merge-back of failed chunks,
 * the consecutive-failure cap, the empty-URL path and the flush lock.
 *
 * The flusher calls the transient functions and home_url() unqualified from
 * inside the StoreDash\Checkout\Funnel namespace, so the doubles below live
 * in that namespace: PHP resolves them before the global ones, which keeps
 * this suite independent of whatever global stubs another suite loaded first.
 * Options use the shared store in tests/bootstrap.php.
 *
 * @package StoreDash\Tests\Checkout
 */

namespace StoreDash\Checkout\Funnel {

	// Each double answers from this suite's own store while a test has it set
	// up, and otherwise hands over to the global function (if any).

	if ( ! function_exists( __NAMESPACE__ . '\get_transient' ) ) {
		function get_transient( $key ) {
			if ( ! isset( $GLOBALS['__funnel_flusher_transients'] ) ) {
				return \function_exists( 'get_transient' ) ? \get_transient( $key ) : false;
			}
			$store = $GLOBALS['__funnel_flusher_transients'];
			return array_key_exists( $key, $store ) ? $store[ $key ] : false;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\set_transient' ) ) {
		function set_transient( $key, $value, $expiration = 0 ) {
			if ( ! isset( $GLOBALS['__funnel_flusher_transients'] ) ) {
				return \function_exists( 'set_transient' ) ? \set_transient( $key, $value, $expiration ) : true;
			}
			$GLOBALS['__funnel_flusher_transients'][ $key ] = $value;
			return true;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\delete_transient' ) ) {
		function delete_transient( $key ) {
			if ( ! isset( $GLOBALS['__funnel_flusher_transients'] ) ) {
				return \function_exists( 'delete_transient' ) ? \delete_transient( $key ) : true;
			}
			unset( $GLOBALS['__funnel_flusher_transients'][ $key ] );
			return true;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\home_url' ) ) {
		function home_url( $path = '' ) {
			if ( ! isset( $GLOBALS['__funnel_flusher_transients'] ) && \function_exists( 'home_url' ) ) {
				return \home_url( $path );
			}
			return 'https://shop.test' . $path;
		}
	}
}

namespace {

	use PHPUnit\Framework\TestCase;
	use StoreDash\Checkout\Funnel\Funnel_Counter;
	use StoreDash\Checkout\Funnel\Funnel_Flusher;

	require_once __DIR__ . '/checkout-stubs.php';
	require_once __DIR__ . '/../../inc/Checkout/Funnel/Funnel_Flusher.php';

	/**
	 * @covers \StoreDash\Checkout\Funnel\Funnel_Flusher
	 */
	class Funnel_FlusherTest extends TestCase {

		const URL = 'https://hooks.test/cart';

		/** @var mixed Counts transient value (false = absent). */
		private $store_value = false;
		/** @var array Store operations, in order. */
		private $store_ops = array();
		/** @var array Recorded sends: [ url, body, headers ]. */
		private $sent = array();
		/** @var array Sender result per call index (default true). */
		private $send_results = array();
		/** @var callable|null Runs inside the sender, before it returns. */
		private $on_send = null;
		/** @var string Resolved webhook URL. */
		private $url = self::URL;
		/** @var int URL resolver calls. */
		private $url_calls = 0;
		/** @var array Options before the test. */
		private $options_before = array();

		protected function setUp(): void {
			$this->store_value   = false;
			$this->store_ops     = array();
			$this->sent          = array();
			$this->send_results  = array();
			$this->on_send       = null;
			$this->url           = self::URL;
			$this->url_calls     = 0;
			$this->options_before = $GLOBALS['__seo_options'];

			$GLOBALS['__seo_options']                = array();
			$GLOBALS['__funnel_flusher_transients'] = array();
		}

		protected function tearDown(): void {
			$GLOBALS['__seo_options'] = $this->options_before;
			unset( $GLOBALS['__funnel_flusher_transients'] );
		}

		private function flusher(): Funnel_Flusher {
			$self = $this;
			return new Funnel_Flusher(
				function ( $op, $value = null ) use ( $self ) {
					$self->store_ops[] = $op;
					if ( 'get' === $op ) {
						return $self->store_value;
					}
					if ( 'set' === $op ) {
						$self->store_value = $value;
						return true;
					}
					$self->store_value = false;
					return true;
				},
				function ( $url, $body, $headers ) use ( $self ) {
					$index        = count( $self->sent );
					$self->sent[] = array( $url, $body, $headers );
					if ( $self->on_send ) {
						call_user_func( $self->on_send, $index );
					}
					return array_key_exists( $index, $self->send_results ) ? $self->send_results[ $index ] : true;
				},
				function () use ( $self ) {
					++$self->url_calls;
					return $self->url;
				}
			);
		}

		/**
		 * `$count` distinct keys, one session each ($sessions overrides),
		 * with a variant padded to `$variant_len` bytes.
		 */
		private function counts( int $count, int $variant_len = 0, int $sessions = 1 ): array {
			$counts = array();
			for ( $i = 0; $i < $count; $i++ ) {
				$variant                = $variant_len > 0 ? str_pad( 'v' . $i, $variant_len, 'x' ) : 'v' . $i;
				$key                    = Funnel_Counter::key( '2026-10-23', 'cart_view', 'mobile', $variant );
				$counts[ $key ] = $sessions;
			}
			return $counts;
		}

		private function rows_of( array $send ): array {
			$decoded = json_decode( $send[1], true );
			return $decoded['rows'];
		}

		/* -------------------------------------------------------------- */
		/* build_payloads                                                   */
		/* -------------------------------------------------------------- */

		public function test_no_rows_builds_no_payloads(): void {
			$this->assertSame( array(), Funnel_Flusher::build_payloads( array(), 12, 'https://shop.test', '2026-10-23T10:00:00+00:00' ) );
			// Zero-session and malformed keys produce no rows either.
			$this->assertSame(
				array(),
				Funnel_Flusher::build_payloads(
					array(
						'2026-10-23|cart_view|mobile|' => 0,
						'not-a-key'                    => 4,
					),
					12,
					'https://shop.test',
					'2026-10-23T10:00:00+00:00'
				)
			);
		}

		public function test_payload_envelope_shape(): void {
			$payloads = Funnel_Flusher::build_payloads(
				array( '2026-10-23|checkout_view|desktop|b' => 3 ),
				12,
				'https://shop.test',
				'2026-10-23T10:00:00+00:00'
			);

			$this->assertSame(
				array(
					array(
						'action'    => 'cart.funnel_batch',
						'store_id'  => 12,
						'store_url' => 'https://shop.test',
						'timestamp' => '2026-10-23T10:00:00+00:00',
						'rows'      => array(
							array(
								'date'     => '2026-10-23',
								'step'     => 'checkout_view',
								'device'   => 'desktop',
								'variant'  => 'b',
								'sessions' => 3,
							),
						),
					),
				),
				$payloads
			);
		}

		public function test_payloads_split_at_the_row_cap(): void {
			$counts   = $this->counts( 4500 );
			$payloads = Funnel_Flusher::build_payloads( $counts, 12, 'https://shop.test', '2026-10-23T10:00:00+00:00' );

			$sizes = array_map(
				function ( $payload ) {
					return count( $payload['rows'] );
				},
				$payloads
			);
			$this->assertSame( array( Funnel_Flusher::CHUNK, Funnel_Flusher::CHUNK, 500 ), $sizes );

			// Nothing lost, nothing duplicated, order kept.
			$all = array();
			foreach ( $payloads as $payload ) {
				$this->assertLessThanOrEqual( Funnel_Flusher::MAX_BODY_BYTES, strlen( wp_json_encode( $payload ) ) );
				$all = array_merge( $all, $payload['rows'] );
			}
			$this->assertSame( Funnel_Counter::rows( $counts ), $all );
		}

		public function test_payloads_split_at_the_byte_cap_before_the_row_cap(): void {
			// ~470 bytes a row: the byte cap trips long before 2000 rows.
			$counts   = $this->counts( 1500, 400 );
			$payloads = Funnel_Flusher::build_payloads( $counts, null, 'https://shop.test', '2026-10-23T10:00:00+00:00' );

			$this->assertGreaterThan( 1, count( $payloads ) );
			$all = array();
			foreach ( $payloads as $index => $payload ) {
				$this->assertNotEmpty( $payload['rows'], 'no empty chunk' );
				$this->assertLessThan( Funnel_Flusher::CHUNK, count( $payload['rows'] ) );
				$this->assertLessThanOrEqual( Funnel_Flusher::MAX_BODY_BYTES, strlen( wp_json_encode( $payload ) ), 'chunk ' . $index . ' fits the body cap' );
				$all = array_merge( $all, $payload['rows'] );
			}
			$this->assertSame( Funnel_Counter::rows( $counts ), $all );

			// Every chunk but the last is full: one more row would not have fitted.
			$first_bytes = strlen( wp_json_encode( $payloads[0] ) );
			$next_row    = strlen( wp_json_encode( $payloads[1]['rows'][0] ) ) + 1;
			$this->assertGreaterThan( Funnel_Flusher::MAX_BODY_BYTES, $first_bytes + $next_row );
		}

		/* -------------------------------------------------------------- */
		/* Pure helpers                                                     */
		/* -------------------------------------------------------------- */

		public function test_store_id_value_is_a_positive_int_or_null(): void {
			$this->assertSame( 12, Funnel_Flusher::store_id_value( '12' ) );
			$this->assertSame( 12, Funnel_Flusher::store_id_value( 12 ) );
			$this->assertNull( Funnel_Flusher::store_id_value( 'abc' ) );
			$this->assertNull( Funnel_Flusher::store_id_value( '0' ) );
			$this->assertNull( Funnel_Flusher::store_id_value( '' ) );
			$this->assertNull( Funnel_Flusher::store_id_value( '-4' ) );
			$this->assertNull( Funnel_Flusher::store_id_value( null ) );
		}

		public function test_sign_is_hex_hmac_sha256_of_the_body(): void {
			$this->assertSame(
				hash_hmac( 'sha256', '{"a":1}', 'secret' ),
				Funnel_Flusher::sign( '{"a":1}', 'secret' )
			);
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', Funnel_Flusher::sign( '{"a":1}', 'secret' ) );
		}

		public function test_stats_option_is_normalized(): void {
			$this->assertSame(
				array(
					'last_flush_at'        => null,
					'consecutive_failures' => 0,
				),
				Funnel_Flusher::stats_option()
			);

			$GLOBALS['__seo_options'][ Funnel_Flusher::STATS_OPTION ] = array(
				'last_flush_at'        => 123,
				'consecutive_failures' => '-2',
			);
			$this->assertSame(
				array(
					'last_flush_at'        => null,
					'consecutive_failures' => 0,
				),
				Funnel_Flusher::stats_option()
			);

			$GLOBALS['__seo_options'][ Funnel_Flusher::STATS_OPTION ] = 'garbage';
			$this->assertSame( 0, Funnel_Flusher::stats_option()['consecutive_failures'] );
		}

		/* -------------------------------------------------------------- */
		/* flush()                                                          */
		/* -------------------------------------------------------------- */

		public function test_empty_store_sends_nothing(): void {
			$this->assertSame( 0, $this->flusher()->flush() );
			$this->assertSame( array(), $this->sent );
			$this->assertSame( 0, $this->url_calls );
			$this->assertFalse( \StoreDash\Checkout\Funnel\get_transient( Funnel_Flusher::LOCK_TRANSIENT ), 'lock released' );
		}

		public function test_empty_url_keeps_the_counts_and_sends_nothing(): void {
			$this->store_value = $this->counts( 3 );
			$this->url         = '';

			$this->assertSame( 0, $this->flusher()->flush() );

			$this->assertSame( array(), $this->sent );
			$this->assertSame( $this->counts( 3 ), $this->store_value, 'transient kept' );
			$this->assertSame( array( 'get' ), $this->store_ops, 'never deleted or rewritten' );
			$this->assertArrayNotHasKey( Funnel_Flusher::STATS_OPTION, $GLOBALS['__seo_options'], 'not counted as a failure' );
			$this->assertFalse( \StoreDash\Checkout\Funnel\get_transient( Funnel_Flusher::LOCK_TRANSIENT ), 'lock released' );
		}

		public function test_delivered_flush_clears_the_counts_and_signs_the_exact_body(): void {
			$this->store_value                                 = array( '2026-10-23|order_placed|desktop|' => 2 );
			$GLOBALS['__seo_options']['woodash_store_id']       = '12';
			$GLOBALS['__seo_options']['woodash_webhook_secret'] = 'whsec';

			$this->assertSame( 1, $this->flusher()->flush() );

			$this->assertFalse( $this->store_value, 'counts cleared' );
			$this->assertCount( 1, $this->sent );
			list( $url, $body, $headers ) = $this->sent[0];
			$this->assertSame( self::URL, $url );
			$this->assertSame(
				array(
					'Content-Type'        => 'application/json',
					'X-WooDash-Signature' => hash_hmac( 'sha256', $body, 'whsec' ),
				),
				$headers
			);

			$payload = json_decode( $body, true );
			$this->assertSame( 'cart.funnel_batch', $payload['action'] );
			$this->assertSame( 12, $payload['store_id'] );
			$this->assertSame( 'https://shop.test', $payload['store_url'] );
			$this->assertNotFalse( strtotime( $payload['timestamp'] ) );
			$this->assertSame(
				array(
					array(
						'date'     => '2026-10-23',
						'step'     => 'order_placed',
						'device'   => 'desktop',
						'variant'  => '',
						'sessions' => 2,
					),
				),
				$payload['rows']
			);

			$stats = Funnel_Flusher::stats_option();
			$this->assertSame( 0, $stats['consecutive_failures'] );
			$this->assertNotFalse( strtotime( (string) $stats['last_flush_at'] ) );
			$this->assertFalse( \StoreDash\Checkout\Funnel\get_transient( Funnel_Flusher::LOCK_TRANSIENT ), 'lock released' );
			$this->assertNotFalse( \StoreDash\Checkout\Funnel\get_transient( Funnel_Flusher::LAST_FLUSH_TRANSIENT ), 'flush start recorded' );
		}

		public function test_no_signature_header_without_a_secret_and_null_store_id_when_unset(): void {
			$this->store_value = $this->counts( 1 );

			$this->assertSame( 1, $this->flusher()->flush() );

			$this->assertSame( array( 'Content-Type' => 'application/json' ), $this->sent[0][2] );
			$payload = json_decode( $this->sent[0][1], true );
			$this->assertArrayHasKey( 'store_id', $payload );
			$this->assertNull( $payload['store_id'] );
		}

		public function test_one_failed_chunk_is_merged_back_into_the_current_counts(): void {
			// ~2 KB a row → three chunks.
			$this->store_value  = $this->counts( 300, 2000, 2 );
			$this->send_results = array( 1 => false );

			// A shopper hit lands while the flush is sending: one key that is
			// also in the failed chunk, one brand-new key.
			$self          = $this;
			$this->on_send = function ( $index ) use ( $self ) {
				if ( 1 !== $index ) {
					return;
				}
				$failed_row        = $self->rows_of( $self->sent[1] )[0];
				$self->store_value = array(
					Funnel_Counter::key( $failed_row['date'], $failed_row['step'], $failed_row['device'], $failed_row['variant'] ) => 5,
					'2026-10-24|cart_view|desktop|' => 7,
				);
			};

			$sent = $this->flusher()->flush();

			$this->assertCount( 3, $this->sent, 'three chunks attempted' );
			$this->assertSame( 2, $sent );

			$failed_rows = $this->rows_of( $this->sent[1] );
			$this->assertNotEmpty( $failed_rows );
			$this->assertIsArray( $this->store_value );
			$this->assertCount( count( $failed_rows ) + 1, $this->store_value, 'failed rows + the new key, delivered rows gone' );

			$first_key = Funnel_Counter::key( $failed_rows[0]['date'], $failed_rows[0]['step'], $failed_rows[0]['device'], $failed_rows[0]['variant'] );
			$last      = $failed_rows[ count( $failed_rows ) - 1 ];
			$last_key  = Funnel_Counter::key( $last['date'], $last['step'], $last['device'], $last['variant'] );
			$this->assertSame( 7, $this->store_value[ $first_key ], 'summed with the hit counted meanwhile (5 + 2)' );
			$this->assertSame( 2, $this->store_value[ $last_key ] );
			$this->assertSame( 7, $this->store_value['2026-10-24|cart_view|desktop|'] );

			foreach ( array( 0, 2 ) as $delivered ) {
				foreach ( $this->rows_of( $this->sent[ $delivered ] ) as $row ) {
					$this->assertArrayNotHasKey(
						Funnel_Counter::key( $row['date'], $row['step'], $row['device'], $row['variant'] ),
						$this->store_value,
						'delivered rows are never re-queued'
					);
				}
			}

			$this->assertSame( 1, Funnel_Flusher::stats_option()['consecutive_failures'] );
		}

		public function test_second_consecutive_failure_still_merges_back(): void {
			$counts            = $this->counts( 3 );
			$this->store_value = $counts;
			$GLOBALS['__seo_options'][ Funnel_Flusher::STATS_OPTION ] = array(
				'last_flush_at'        => '2026-10-23T09:00:00+00:00',
				'consecutive_failures' => 1,
			);
			$this->send_results = array( 0 => false );

			$this->assertSame( 0, $this->flusher()->flush() );

			$this->assertSame( $counts, $this->store_value );
			$this->assertSame( 2, Funnel_Flusher::stats_option()['consecutive_failures'] );
		}

		public function test_rows_are_dropped_on_the_third_consecutive_failure(): void {
			$this->store_value = $this->counts( 3 );
			$GLOBALS['__seo_options'][ Funnel_Flusher::STATS_OPTION ] = array(
				'last_flush_at'        => '2026-10-23T09:00:00+00:00',
				'consecutive_failures' => Funnel_Flusher::MAX_FAILURES - 1,
			);
			$this->send_results = array( 0 => false );

			$this->assertSame( 0, $this->flusher()->flush() );

			$this->assertCount( 1, $this->sent );
			$this->assertFalse( $this->store_value, 'dropped, not merged back' );
			$this->assertNotContains( 'set', $this->store_ops );
			$this->assertSame( Funnel_Flusher::MAX_FAILURES, Funnel_Flusher::stats_option()['consecutive_failures'] );
		}

		public function test_full_success_resets_the_failure_counter(): void {
			$this->store_value = $this->counts( 3 );
			$GLOBALS['__seo_options'][ Funnel_Flusher::STATS_OPTION ] = array(
				'last_flush_at'        => '2026-10-23T09:00:00+00:00',
				'consecutive_failures' => Funnel_Flusher::MAX_FAILURES - 1,
			);

			$this->assertSame( 1, $this->flusher()->flush() );

			$this->assertFalse( $this->store_value );
			$this->assertSame( 0, Funnel_Flusher::stats_option()['consecutive_failures'] );
			$this->assertFalse( $GLOBALS['__seo_option_autoload'][ Funnel_Flusher::STATS_OPTION ], 'stats option is not autoloaded' );
		}

		public function test_flush_does_nothing_while_the_lock_is_held(): void {
			$counts            = $this->counts( 3 );
			$this->store_value = $counts;
			\StoreDash\Checkout\Funnel\set_transient( Funnel_Flusher::LOCK_TRANSIENT, 1, Funnel_Flusher::LOCK_TTL );

			$this->assertSame( 0, $this->flusher()->flush() );

			$this->assertSame( array(), $this->sent );
			$this->assertSame( array(), $this->store_ops, 'counts not even read' );
			$this->assertSame( $counts, $this->store_value );
			$this->assertSame( 1, \StoreDash\Checkout\Funnel\get_transient( Funnel_Flusher::LOCK_TRANSIENT ), 'the other flush keeps its lock' );
			$this->assertFalse( \StoreDash\Checkout\Funnel\get_transient( Funnel_Flusher::LAST_FLUSH_TRANSIENT ) );
		}
	}
}
