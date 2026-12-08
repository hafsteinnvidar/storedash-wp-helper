<?php
/**
 * Rewards credit belongs to the account (user id), not the email
 * (store-credit ultra audit 2026-12-02, plan
 * rewards-credit-accounts-only-claim-2026-12-02):
 * - MF-5: an account registered with (or changed to) a guest's email can
 *   neither see nor spend credit sitting under that email without its user id;
 * - guest orders never earn (order note once); a checkout-created account's
 *   order earns with its user id;
 * - MF-8: an account email change re-keys the account's rows (revision bumped)
 *   and the balance, history and spending follow the user;
 * - credit/grant + credit/adjust refuse an email with no account.
 *
 * Real Ledger / Spend_Handler / Earn_Handler / controller logic on the
 * in-memory ledger double.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Controllers\Credit_Balance_Controller;
use StoreDash\Credit\Controllers\Credit_Grant_Controller;
use StoreDash\Credit\Engine\Earn_Handler;
use StoreDash\Credit\Engine\Email_Change_Handler;
use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\Credit\Ledger;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/credit-engine-stubs.php';
require_once __DIR__ . '/Spend_HandlerTest.php'; // Spend_Test_Order + GC doubles.
require_once __DIR__ . '/Credit_ControllersTest.php'; // WP_REST_Request double + controller stubs.
require_once __DIR__ . '/../../inc/Credit/Engine/Fee_Calculator.php';
require_once __DIR__ . '/../../inc/Credit/Engine/Email_Change_Handler.php';

if ( ! function_exists( 'esc_html' ) ) {
	// Same semantics as the DK / SEO / opt-in stubs (whichever loads first wins).
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

/** Cart double for Spend_Handler::cart_state(). */
class Accounts_Test_Cart {
	public $items = array();
	public function get_cart() {
		return $this->items;
	}
}

/** Eligibility double for the spend side: nothing excluded, nothing on sale. */
class Accounts_Test_Spend_Eligibility {
	public function product_excluded( $product, $settings ) {
		return false;
	}
	public function is_on_sale( $product ) {
		return false;
	}
}

/** Eligibility double: product 8 is a gift card, nothing else excluded or on sale. */
class Accounts_Test_Gift_Card_Eligibility extends Accounts_Test_Spend_Eligibility {
	public function is_gift_card( $product ) {
		return $product && 8 === (int) $product->get_id();
	}
}

/**
 * @covers \StoreDash\Credit\Ledger
 * @covers \StoreDash\Credit\Engine\Spend_Handler
 * @covers \StoreDash\Credit\Engine\Earn_Handler::maybe_earn
 * @covers \StoreDash\Credit\Engine\Email_Change_Handler
 * @covers \StoreDash\Credit\Controllers\Credit_Balance_Controller::me
 * @covers \StoreDash\Credit\Controllers\Credit_Grant_Controller
 */
class Accounts_Only_CreditTest extends TestCase {

	const VICTIM = 'victim@example.com';

	/** @var Memory_Ledger */
	private $ledger;

	/** @var array user id => account email (mutable: email changes). */
	private static $accounts = array();

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals']                        = 0;
		$GLOBALS['__seo_options'][ Settings::OPTION ]            = array(
			'enabled'        => true,
			'earn_on_status' => 'completed',
		);
		$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ] = '2026-10-01 00:00:00';
		self::$accounts                                          = array(
			9  => self::VICTIM, // Attacker registered with the victim's email (unverified).
			5  => 'old@example.com',
			42 => 'buyer@example.com',
		);
		$GLOBALS['sd_test_user_lookup'] = static function ( $field, $value ) {
			foreach ( self::$accounts as $id => $email ) {
				if ( ( 'id' === $field && $id === (int) $value ) || ( 'email' === $field && strtolower( (string) $value ) === $email ) ) {
					return (object) array(
						'ID'         => $id,
						'user_email' => $email,
						'roles'      => array( 'customer' ),
					);
				}
			}
			return false;
		};
		$this->silence_session_warnings();
		$this->set_auth_flag( false );
		$this->ledger = new Memory_Ledger();
	}

	/** credit/me refuses a consumer-key identity; make sure none leaks in from another suite. */
	private function set_auth_flag( bool $value ): void {
		$prop = new ReflectionProperty( StoreDash_Auth_Handler::class, 'authenticated_here' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $value );
	}

	protected function tearDown(): void {
		restore_error_handler();
		$GLOBALS['__test_price_decimals'] = 2;
		unset(
			$GLOBALS['__seo_options'][ Settings::OPTION ],
			$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ],
			$GLOBALS['sd_test_user_lookup'],
			$GLOBALS['__credit_test_user_id']
		);
		if ( class_exists( 'DK_Test_WP' ) ) {
			DK_Test_WP::$user_id = 0;
		}
	}

	/** Credit_Request::clear() reads WC()->session; the bootstrap WC() has none. */
	private function silence_session_warnings(): void {
		$previous = null;
		$previous = set_error_handler(
			static function ( $errno, $errstr, ...$rest ) use ( &$previous ) {
				if ( false !== strpos( $errstr, '$session' ) ) {
					return true;
				}
				return $previous ? call_user_func( $previous, $errno, $errstr, ...$rest ) : false;
			}
		);
	}

	/**
	 * Make get_current_user_id() / is_user_logged_in() answer for $id.
	 * Declared at run time (not file scope) so the DK suite's own stub keeps
	 * winning in a full run; drive whichever one is active.
	 */
	private function act_as( int $id ): void {
		if ( ! function_exists( 'get_current_user_id' ) ) {
			function get_current_user_id() {
				return (int) ( $GLOBALS['__credit_test_user_id'] ?? 0 );
			}
		}
		if ( ! function_exists( 'is_user_logged_in' ) ) {
			function is_user_logged_in() {
				return get_current_user_id() > 0;
			}
		}
		$GLOBALS['__credit_test_user_id'] = $id;
		if ( class_exists( 'DK_Test_WP' ) ) {
			DK_Test_WP::$user_id = $id;
		}
	}

	private function guest_row( string $email, float $amount, string $idem = 'earn:1' ): void {
		$this->ledger->add_credit(
			array(
				'customer_key' => $email,
				'user_id'      => null,
				'idem_key'     => $idem,
				'amount'       => $amount,
			)
		);
	}

	private function spend_order( int $id, int $customer_id, float $fee ): Spend_Test_Order {
		$order              = new Spend_Test_Order();
		$order->id          = $id;
		$order->customer_id = $customer_id;
		$order->status      = 'pending';
		$order->lines       = array( 1 => new GC_Test_Item( 1000 ) );
		$order->fees        = array( 20 => new GC_Test_Item( -$fee, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) ) );
		$order->total       = max( 0.0, 1000 - $fee );
		return $order;
	}

	private function earn_order( int $id, int $customer_id, string $billing ): Credit_Test_Order {
		$order                = new Credit_Test_Order();
		$order->id            = $id;
		$order->total         = 1000.0;
		$order->status        = 'completed';
		$order->customer_id   = $customer_id;
		$order->billing_email = $billing;
		$order->lines         = array( new Credit_Test_Line( 1000, 0.0, new WC_Product( 7 ) ) );
		return $order;
	}

	private function earn_handler(): Earn_Handler {
		return new Earn_Handler(
			$this->ledger,
			new Credit_Test_Rules(
				array(
					array(
						'supabase_id' => 'r1',
						'name'        => '10%',
						'enabled'     => true,
						'priority'    => 0,
						'kind'        => 'percent',
						'value'       => 10,
						'conditions'  => array(),
					),
				)
			),
			new Credit_Test_Eligibility()
		);
	}

	// ----- MF-5: unverified account email vs guest credit ----------------

	public function test_mf5_account_with_guest_email_cannot_spend_guest_credit(): void {
		$this->guest_row( self::VICTIM, 1000 );

		$threw = false;
		try {
			( new Spend_Handler( $this->ledger, new stdClass() ) )->on_classic_order_processed( 88, array(), $this->spend_order( 88, 9, 1000 ) );
		} catch ( \Exception $e ) {
			$threw = true;
		}

		$this->assertTrue( $threw, 'reserve must refuse' );
		$this->assertSame( 1000.0, $this->ledger->balance( self::VICTIM ), 'victim guest credit must remain unspent' );
		$this->assertCount( 1, $this->ledger->rows, 'no spend row written' );
	}

	public function test_mf5_credit_me_shows_nothing_of_the_guest_rows(): void {
		$this->guest_row( self::VICTIM, 1000 );
		$this->act_as( 9 );

		$result = ( new Credit_Balance_Controller( $this->ledger ) )->me( new WP_REST_Request() );

		$this->assertIsArray( $result );
		$this->assertSame( self::VICTIM, $result['email'] );
		$this->assertSame( 0.0, (float) $result['balance'] );
		$this->assertSame( array(), $result['entries'], 'no ledger history, order ids or notes leak' );
		$this->assertNull( $result['expiring_next'] );
	}

	public function test_mf5_cart_state_balance_is_the_accounts_own_rows(): void {
		$this->guest_row( self::VICTIM, 1000 );
		$this->ledger->add_credit(
			array(
				'customer_key' => self::VICTIM,
				'user_id'      => 9,
				'idem_key'     => 'grant:own',
				'amount'       => 300,
				'type'         => Ledger::TYPE_MANUAL,
			)
		);
		$this->act_as( 9 );
		$cart        = new Accounts_Test_Cart();
		$cart->items = array(
			'k' => array(
				'data'       => new WC_Product( 7 ),
				'line_total' => 1000,
				'line_tax'   => 0,
			),
		);

		$state = ( new Spend_Handler( $this->ledger, new Accounts_Test_Spend_Eligibility() ) )->cart_state(
			$cart,
			array(
				'apply'  => true,
				'amount' => null,
			)
		);

		$this->assertSame( 300.0, $state['balance'] );
		$this->assertSame( 300.0, $state['applied'] );
	}

	/**
	 * `spend_on_gift_cards` (default on): off → gift card lines are not
	 * something Rewards credit can pay for.
	 */
	public function test_spend_on_gift_cards_setting_decides_whether_credit_pays_for_gift_cards(): void {
		$this->ledger->add_credit(
			array(
				'customer_key' => self::VICTIM,
				'user_id'      => 9,
				'idem_key'     => 'grant:gc',
				'amount'       => 5000,
				'type'         => Ledger::TYPE_MANUAL,
			)
		);
		$this->act_as( 9 );
		$cart        = new Accounts_Test_Cart();
		$cart->items = array(
			'goods' => array(
				'data'       => new WC_Product( 7 ),
				'line_total' => 1000,
				'line_tax'   => 0,
			),
			'card'  => array(
				'data'       => new WC_Product( 8 ),
				'line_total' => 2000,
				'line_tax'   => 0,
			),
		);
		$state = function () use ( $cart ) {
			return ( new Spend_Handler( $this->ledger, new Accounts_Test_Gift_Card_Eligibility() ) )->cart_state(
				$cart,
				array(
					'apply'  => true,
					'amount' => null,
				)
			);
		};

		$this->assertTrue( Settings::normalize( array() )['spend_on_gift_cards'], 'allowed unless the store turns it off' );
		$this->assertSame( 3000.0, $state()['eligible'], 'default: the gift card line counts' );

		$GLOBALS['__seo_options'][ Settings::OPTION ]['spend_on_gift_cards'] = false;
		$off = $state();
		$this->assertSame( 1000.0, $off['eligible'], 'off: only the other goods' );
		$this->assertSame( 1000.0, $off['applied'] );
	}

	public function test_mf5_guest_shopper_has_no_cart_balance(): void {
		$this->guest_row( self::VICTIM, 1000 );
		$this->act_as( 0 );

		$state = ( new Spend_Handler( $this->ledger, new Accounts_Test_Spend_Eligibility() ) )->cart_state(
			new Accounts_Test_Cart(),
			array(
				'apply'  => true,
				'amount' => null,
			)
		);

		$this->assertSame( 0.0, $state['balance'] );
	}

	public function test_account_spends_its_own_rows_and_the_spend_row_carries_the_user(): void {
		$this->guest_row( self::VICTIM, 1000, 'earn:guest' );
		$this->ledger->add_credit(
			array(
				'customer_key' => self::VICTIM,
				'user_id'      => 9,
				'idem_key'     => 'earn:own',
				'amount'       => 400,
			)
		);

		( new Spend_Handler( $this->ledger, new stdClass() ) )->on_classic_order_processed( 90, array(), $this->spend_order( 90, 9, 400 ) );

		$spend = $this->ledger->find_by_idem( 'spend:90' );
		$this->assertSame( 9, (int) $spend->user_id );
		$this->assertSame( self::VICTIM, $spend->customer_key );
		$this->assertSame( 0.0, $this->ledger->balance_for_user( 9 ) );
		$this->assertSame( 1000.0, (float) $this->ledger->find_by_idem( 'earn:guest' )->remaining, 'guest row untouched' );
	}

	// ----- Earn: accounts only -------------------------------------------

	public function test_guest_order_earns_nothing_and_notes_it_once(): void {
		$order   = $this->earn_order( 300, 0, 'guest@example.com' );
		$handler = $this->earn_handler();

		$this->assertNull( $handler->maybe_earn( $order, Settings::get() ) );
		$this->assertNull( $handler->maybe_earn( $order, Settings::get() ), 'second hook (processing → completed)' );

		$this->assertSame( array(), $this->ledger->rows );
		$this->assertSame( array( 'No rewards credit: guest order.' ), $order->notes );
		$this->assertSame( '1', $order->get_meta( Earn_Handler::META_GUEST_NOTED ) );
	}

	public function test_account_created_at_checkout_earns_with_its_user_id(): void {
		// Account_Prompt: the account exists by the time the order is created.
		$order = $this->earn_order( 301, 42, 'Typed@Billing.com' );

		$result = $this->earn_handler()->maybe_earn( $order, Settings::get() );

		$this->assertNotNull( $result );
		$this->assertSame( 42, (int) $result['row']->user_id );
		$this->assertSame( 'buyer@example.com', $result['row']->customer_key, 'account email, never the typed billing email' );
		$this->assertSame( 100.0, $this->ledger->balance_for_user( 42 ) );
	}

	// ----- MF-8: account email change ------------------------------------

	public function test_mf8_balance_history_and_spend_follow_the_user_after_email_change(): void {
		$this->ledger->revision_clock = '1000';
		$this->ledger->add_credit(
			array(
				'customer_key' => 'old@example.com',
				'user_id'      => 5,
				'idem_key'     => 'earn:1',
				'amount'       => 1000,
			)
		);
		$this->guest_row( 'old@example.com', 70, 'earn:guest-old' ); // Guest row under the old email.
		$this->guest_row( 'someone@example.com', 50, 'earn:other' );
		$this->ledger->add_credit(
			array(
				'customer_key' => 'x@example.com',
				'user_id'      => 6,
				'idem_key'     => 'earn:other-user',
				'amount'       => 30,
			)
		);
		$before = (int) $this->ledger->find_by_idem( 'earn:1' )->revision;

		// Ordinary account email edit: wp_users.user_email changes.
		self::$accounts[5] = 'new@example.com';
		$moved             = ( new Email_Change_Handler( $this->ledger ) )->on_profile_update( 5, (object) array( 'user_email' => 'Old@Example.com' ) );

		$this->assertCount( 1, $moved );
		$row = $this->ledger->find_by_idem( 'earn:1' );
		$this->assertSame( 'new@example.com', $row->customer_key );
		$this->assertGreaterThan( $before, (int) $row->revision, 'revision bumped so the mirror applies it' );
		$this->assertSame( 1000.0, $this->ledger->balance_for_user( 5 ), 'same user, same earned credit' );
		$this->assertCount( 1, $this->ledger->entries_for_user( 5 ), 'history follows the user' );
		$this->assertSame( 'old@example.com', $this->ledger->find_by_idem( 'earn:guest-old' )->customer_key, 'guest row never moved' );
		$this->assertSame( 'someone@example.com', $this->ledger->find_by_idem( 'earn:other' )->customer_key );
		$this->assertSame( 'x@example.com', $this->ledger->find_by_idem( 'earn:other-user' )->customer_key );

		( new Spend_Handler( $this->ledger, new stdClass() ) )->on_classic_order_processed( 91, array(), $this->spend_order( 91, 5, 500 ) );
		$spend = $this->ledger->find_by_idem( 'spend:91' );
		$this->assertSame( 'new@example.com', $spend->customer_key );
		$this->assertSame( 500.0, $this->ledger->balance_for_user( 5 ) );
	}

	public function test_mf8_balance_follows_the_user_even_before_any_rekey(): void {
		$this->ledger->add_credit(
			array(
				'customer_key' => 'old@example.com',
				'user_id'      => 5,
				'idem_key'     => 'earn:1',
				'amount'       => 1000,
			)
		);
		self::$accounts[5] = 'new@example.com'; // profile_update not run (yet).
		$this->act_as( 5 );

		$result = ( new Credit_Balance_Controller( $this->ledger ) )->me( new WP_REST_Request() );

		$this->assertSame( 1000.0, (float) $result['balance'] );
		$this->assertSame( 'new@example.com', $result['email'] );
	}

	public function test_profile_update_without_an_email_change_touches_nothing(): void {
		$this->ledger->add_credit(
			array(
				'customer_key' => 'old@example.com',
				'user_id'      => 5,
				'idem_key'     => 'earn:1',
				'amount'       => 1000,
			)
		);
		$revision = $this->ledger->find_by_idem( 'earn:1' )->revision;
		$handler  = new Email_Change_Handler( $this->ledger );

		$this->assertSame( array(), $handler->on_profile_update( 5, (object) array( 'user_email' => ' OLD@example.com ' ) ) );
		$this->assertSame( array(), $handler->on_profile_update( 5, null ) );
		$this->assertSame( $revision, $this->ledger->find_by_idem( 'earn:1' )->revision );
	}

	public function test_rekey_user_moves_every_row_of_the_user_including_spends(): void {
		$this->ledger->add_credit(
			array(
				'customer_key' => 'old@example.com',
				'user_id'      => 5,
				'idem_key'     => 'earn:1',
				'amount'       => 1000,
			)
		);
		$this->ledger->consume_for_user( 5, 'old@example.com', 200, array( 'idem_key' => 'spend:1' ) );

		$moved = $this->ledger->rekey_user( 5, ' New@Example.com' );

		$this->assertCount( 2, $moved );
		foreach ( $moved as $row ) {
			$this->assertSame( 'new@example.com', $row->customer_key );
		}
		$this->assertSame( array(), $this->ledger->rekey_user( 5, 'new@example.com' ), 'idempotent' );
		$this->assertSame( array(), $this->ledger->rekey_user( 0, 'x@example.com' ) );
	}

	// ----- Ledger: user-scoped consume -----------------------------------

	public function test_consume_for_user_never_touches_rows_without_its_user_id(): void {
		$this->guest_row( self::VICTIM, 1000 );

		$result = $this->ledger->consume_for_user( 9, self::VICTIM, 100, array( 'idem_key' => 'spend:x' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_insufficient', $result->get_error_code() );
		$this->assertInstanceOf( WP_Error::class, $this->ledger->consume_for_user( 0, self::VICTIM, 100, array( 'idem_key' => 'spend:y' ) ) );
		$this->assertSame( 0.0, $this->ledger->balance_for_user( 0 ) );
		$this->assertSame( array(), $this->ledger->entries_for_user( 0 ) );
	}

	public function test_email_keyed_merchant_balance_still_sees_every_row_under_the_email(): void {
		$this->guest_row( self::VICTIM, 1000 );
		$this->ledger->add_credit(
			array(
				'customer_key' => self::VICTIM,
				'user_id'      => 9,
				'idem_key'     => 'grant:1',
				'amount'       => 300,
				'type'         => Ledger::TYPE_MANUAL,
			)
		);

		$this->assertSame( 1300.0, $this->ledger->balance( self::VICTIM ) );
		$this->assertSame( 300.0, $this->ledger->balance_for_user( 9 ) );
	}

	// ----- grant / adjust need an account --------------------------------

	public function test_grant_to_an_email_without_account_is_refused(): void {
		$result = ( new Credit_Grant_Controller( $this->ledger ) )->grant(
			new WP_REST_Request( array( 'email' => 'nobody@example.com', 'amount' => 100, 'idem_key' => 'g1' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_no_account', $result->get_error_code() );
		$this->assertSame( 400, $result->data['status'] );
		$this->assertSame( array(), $this->ledger->rows );
	}

	public function test_adjust_for_an_email_without_account_is_refused(): void {
		$this->guest_row( 'nobody@example.com', 100 );

		$result = ( new Credit_Grant_Controller( $this->ledger ) )->adjust(
			new WP_REST_Request( array( 'email' => 'nobody@example.com', 'amount' => -10, 'idem_key' => 'a1', 'note' => 'n' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_no_account', $result->get_error_code() );
		$this->assertSame( 100.0, $this->ledger->balance( 'nobody@example.com' ) );
	}

	public function test_grant_writes_the_user_id_and_adjust_takes_only_the_accounts_rows(): void {
		$this->guest_row( 'buyer@example.com', 500, 'earn:guest' );
		$controller = new Credit_Grant_Controller( $this->ledger );

		$granted = $controller->grant( new WP_REST_Request( array( 'email' => 'Buyer@Example.com', 'amount' => 100, 'idem_key' => 'g1' ) ) );
		$this->assertIsArray( $granted );
		$this->assertSame( 42, (int) $this->ledger->find_by_idem( 'grant:g1' )->user_id );

		$adjusted = $controller->adjust( new WP_REST_Request( array( 'email' => 'buyer@example.com', 'amount' => -300, 'idem_key' => 'a1', 'note' => 'fix' ) ) );
		$this->assertIsArray( $adjusted );
		$this->assertEquals( -100.0, (float) $this->ledger->find_by_idem( 'adjust:a1' )->amount, 'capped at the account balance' );
		$this->assertSame( 42, (int) $this->ledger->find_by_idem( 'adjust:a1' )->user_id );
		$this->assertSame( 500.0, (float) $this->ledger->find_by_idem( 'earn:guest' )->remaining, 'guest row untouched' );
	}
}
