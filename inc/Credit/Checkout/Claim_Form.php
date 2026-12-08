<?php
/**
 * "Claim past orders" on classic (non-headless) stores: the emailed link opens
 * WooCommerce My Account with `?credit_claim_token=`.
 *
 *  - Logged out: WooCommerce shows its login form; a hidden `redirect` keeps
 *    the token, so the shopper lands back here after logging in.
 *  - Logged in: a "Claim" button above the account content. Opening the link
 *    claims nothing — only the POST does (nonce-checked), for the logged-in
 *    account. A token issued to another account answers "not valid for the
 *    account you are logged in to".
 *
 * Headless storefronts read the same query arg on their credit page and call
 * `POST storedash/v1/credit/claim` with the customer token instead.
 *
 * @package StoreDash\Credit\Checkout
 * @since   1.38.0
 */

namespace StoreDash\Credit\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Controllers\Credit_Claim_Controller;
use StoreDash\Credit\Engine\Claim_Service;

/**
 * My Account claim form.
 *
 * @since 1.38.0
 */
class Claim_Form {

	/**
	 * Nonce action + field, and the submit field name.
	 */
	const NONCE_ACTION = 'storedash_credit_claim';
	const NONCE_FIELD  = 'storedash_credit_claim_nonce';
	const SUBMIT_FIELD = 'storedash_credit_claim';

	/**
	 * Claim service.
	 *
	 * @var Claim_Service
	 */
	protected $service;

	/**
	 * Constructor.
	 *
	 * @param Claim_Service $service Claim service.
	 */
	public function __construct( Claim_Service $service ) {
		$this->service = $service;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_action( 'template_redirect', array( $this, 'handle_submit' ) );
		add_action( 'woocommerce_account_content', array( $this, 'render' ), 5 );
		add_action( 'woocommerce_login_form_start', array( $this, 'render_login_hint' ) );
		add_action( 'woocommerce_login_form_end', array( $this, 'keep_token_through_login' ) );
	}

	/**
	 * A well-formed token from the link, or ''.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function clean_token( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = strtolower( trim( $value ) );
		return preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : '';
	}

	/**
	 * Token in the current page's link.
	 *
	 * @return string
	 */
	protected function link_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: only decides whether to show the form; the claim itself is the nonce-checked POST.
		return isset( $_GET[ Claim_Service::LINK_PARAM ] ) ? self::clean_token( wp_unslash( $_GET[ Claim_Service::LINK_PARAM ] ) ) : '';
	}

	/**
	 * Handle the form POST: claim for the logged-in account, then back to
	 * My Account (without the token) with a notice.
	 */
	public function handle_submit(): void {
		if ( ! isset( $_POST[ self::SUBMIT_FIELD ] ) || ! is_user_logged_in() ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wc_add_notice( __( 'Your session has expired. Please open the link from the email again.', 'storedash' ), 'error' );
			return;
		}

		$token  = isset( $_POST['token'] ) ? self::clean_token( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_token() allows 64 hex chars only.
		$result = $this->service->redeem( get_current_user_id(), $token, (string) \StoreDash_Helpers::get_client_ip() );

		if ( null === $result ) {
			wc_add_notice( __( 'Too many attempts. Please try again shortly.', 'storedash' ), 'error' );
		} elseif ( Claim_Service::RESULT_OK !== $result['status'] ) {
			wc_add_notice( Credit_Claim_Controller::failure_message( $result['status'] ), 'error' );
		} elseif ( $result['amount'] > 0 ) {
			/* translators: %s: rewards credit amount */
			wc_add_notice( sprintf( __( 'Your earlier orders were added to your account, with %s in rewards credit.', 'storedash' ), wc_price( $result['amount'] ) ) );
		} else {
			wc_add_notice( __( 'Your earlier orders were added to your account.', 'storedash' ) );
		}

		wp_safe_redirect( $this->account_page_url() );
		exit;
	}

	/**
	 * The claim button, above the My Account content, when the page was opened
	 * from a claim link.
	 */
	public function render(): void {
		$token = $this->link_token();
		if ( '' === $token || ! $this->service->claim_enabled() ) {
			return;
		}
		?>
		<form method="post" class="woocommerce-info storedash-credit-claim">
			<p>
				<?php
				printf(
					/* translators: %s: the logged-in account's email address */
					esc_html__( 'Claim rewards credit for your earlier orders. They will be added to the account %s.', 'storedash' ),
					'<strong>' . esc_html( $this->account_email() ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped here.
				);
				?>
			</p>
			<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>" />
			<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
			<button type="submit" class="button" name="<?php echo esc_attr( self::SUBMIT_FIELD ); ?>" value="1"><?php esc_html_e( 'Claim my rewards credit', 'storedash' ); ?></button>
		</form>
		<?php
	}

	/**
	 * One line above the login form when it was reached from a claim link.
	 */
	public function render_login_hint(): void {
		if ( '' === $this->link_token() || ! $this->service->claim_enabled() ) {
			return;
		}
		echo '<p class="storedash-credit-claim-hint">' . esc_html__( 'Log in to the account you just created to claim your rewards credit.', 'storedash' ) . '</p>';
	}

	/**
	 * Keep the token through WooCommerce's login (it honours a posted `redirect`).
	 */
	public function keep_token_through_login(): void {
		$token = $this->link_token();
		if ( '' === $token ) {
			return;
		}
		$url = add_query_arg( Claim_Service::LINK_PARAM, $token, $this->account_page_url() );
		echo '<input type="hidden" name="redirect" value="' . esc_url( $url ) . '" />';
	}

	/**
	 * Logged-in account's email (seam for tests).
	 *
	 * @return string
	 */
	protected function account_email(): string {
		$user = wp_get_current_user();
		return $user ? (string) $user->user_email : '';
	}

	/**
	 * WooCommerce My Account URL (seam for tests).
	 *
	 * @return string
	 */
	protected function account_page_url(): string {
		return (string) wc_get_page_permalink( 'myaccount' );
	}
}
