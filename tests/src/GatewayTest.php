<?php
/**
 * Mollie gateway test.
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay
 */

namespace Pronamic\WordPress\Pay\Gateways\Mollie;

use DateTimeImmutable;
use DateTimeZone;
use Pronamic\WordPress\Http\Factory;
use Pronamic\WordPress\Mollie\BankTransferPaymentRequest;
use Pronamic\WordPress\Mollie\Client;
use Pronamic\WordPress\Mollie\Customer as MollieCustomer;
use Pronamic\WordPress\Mollie\Payment as MolliePayment;
use Pronamic\WordPress\Mollie\PaymentRequest;
use Pronamic\WordPress\Money\Money;
use Pronamic\WordPress\Pay\Customer;
use Pronamic\WordPress\Pay\Core\PaymentMethods;
use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionInterval;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionPhase;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionsDataStoreCPT;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Gateway test.
 *
 * @version 2.0.9
 */
class GatewayTest extends TestCase {
	/**
	 * Gateway
	 *
	 * @var Gateway
	 */
	private $gateway;

	/**
	 * Config ID.
	 *
	 * @var int
	 */
	private $config_id = 1;

	/**
	 * HTTP factory.
	 *
	 * @var Factory
	 */
	private $factory;

	/**
	 * Setup gateway test.
	 */
	public function set_up() {
		parent::set_up();

		$this->factory = new Factory();

		$this->factory->fake( 'https://api.mollie.com/v2/methods/ideal?include=issuers', __DIR__ . '/../http/api-mollie-com-v2-methods-ideal.http' );

		$this->factory->fake( 'https://api.mollie.com/v2/methods?includeWallets=applepay&resource=payments&sequenceType=oneoff', __DIR__ . '/../http/api-mollie-com-v2-methods-oneoff.http' );
		$this->factory->fake( 'https://api.mollie.com/v2/methods?includeWallets=applepay&resource=payments&sequenceType=recurring', __DIR__ . '/../http/api-mollie-com-v2-methods-recurring.http' );
		$this->factory->fake( 'https://api.mollie.com/v2/methods?includeWallets=applepay&resource=payments&sequenceType=first', __DIR__ . '/../http/api-mollie-com-v2-methods-recurring.http' );
		$this->factory->fake( 'https://api.mollie.com/v2/methods?includeWallets=applepay&resource=orders&sequenceType=oneoff', __DIR__ . '/../http/api-mollie-com-v2-methods-oneoff.http' );
		$this->factory->fake( 'https://api.mollie.com/v2/methods?includeWallets=applepay&resource=orders&sequenceType=recurring', __DIR__ . '/../http/api-mollie-com-v2-methods-recurring.http' );
		$this->factory->fake( 'https://api.mollie.com/v2/methods?includeWallets=applepay&resource=orders&sequenceType=first', __DIR__ . '/../http/api-mollie-com-v2-methods-recurring.http' );

		$this->set_gateway(
			[
				'id' => $this->config_id,
			]
		);
	}

	/**
	 * Set gateway.
	 *
	 * @param array $args Config settings arguments.
	 */
	private function set_gateway( $args = [] ) {
		$config = new Config();

		foreach ( $args as $key => $value ) {
			$config->{$key} = $value;

			if ( 'id' === $key ) {
				$this->config_id = $value;
			}
		}

		$this->gateway = new Gateway( $config );
	}

	/**
	 * Test bank transfer payment request.
	 */
	public function test_bank_transfer_payment_request() {
		$this->set_gateway(
			[
				'due_date_days' => 12,
			]
		);

		$request = $this->get_payment_request( PaymentMethods::BANK_TRANSFER );

		$this->assertInstanceOf( BankTransferPaymentRequest::class, $request );

		$data = (array) $request->jsonSerialize();

		$expected_due_date = new DateTimeImmutable( '+12 days', new DateTimeZone( 'Europe/Amsterdam' ) );

		$this->assertSame( $expected_due_date->format( 'Y-m-d' ), $data['dueDate'] );
	}

	/**
	 * Test non-bank transfer payment request.
	 */
	public function test_non_bank_transfer_payment_request() {
		$this->set_gateway(
			[
				'due_date_days' => 12,
			]
		);

		$request = $this->get_payment_request( PaymentMethods::IDEAL );

		$this->assertInstanceOf( PaymentRequest::class, $request );
		$this->assertNotInstanceOf( BankTransferPaymentRequest::class, $request );
		$this->assertArrayNotHasKey( 'dueDate', (array) $request->jsonSerialize() );
	}

	/**
	 * Get Mollie payment request for a payment method.
	 *
	 * @param string $payment_method Payment method.
	 * @return PaymentRequest
	 */
	private function get_payment_request( $payment_method ) {
		$payment = new Payment();

		$payment->set_description( 'Test payment' );
		$payment->set_total_amount( new Money( '10', 'EUR' ) );
		$payment->set_payment_method( $payment_method );
		$payment->set_meta( 'mollie_sequence_type', 'recurring' );

		$method = new \ReflectionMethod( $this->gateway, 'get_payment_request' );

		$request = $method->invoke( $this->gateway, $payment );

		$this->assertInstanceOf( PaymentRequest::class, $request );

		return $request;
	}

	/**
	 * Test webhook url.
	 *
	 * @param string      $home_url Home URL.
	 * @param Payment     $payment  Payment.
	 * @param string|null $expected Expected value.
	 *
	 * @dataProvider webhook_url_provider
	 */
	public function test_webhook_url( $home_url, Payment $payment, $expected ) {
		$filter_home_url = function ( $url ) use ( $home_url ) {
			$url = $home_url;

			return $url;
		};

		add_filter( 'home_url', $filter_home_url );

		$this->assertEquals( $expected, $this->gateway->get_webhook_url( $payment ) );

		remove_filter( 'home_url', $filter_home_url );
	}

	/**
	 * Webhook URL data provider.
	 *
	 * @link https://github.com/WordPress/WordPress/blob/5.3/wp-includes/rest-api.php#L329-L400
	 * @return array
	 */
	public function webhook_url_provider() {
		$home_url = 'https://example.org/';

		$filter_home_url = function ( $url ) use ( $home_url ) {
			$url = $home_url;

			return $url;
		};

		add_filter( 'home_url', $filter_home_url );

		// Payments resource.
		$payment = new Payment();

		$payment->set_id( 1 );

		$payments_webhook_url = \rest_url( Integration::REST_ROUTE_NAMESPACE . '/payments/webhook/1' );

		remove_filter( 'home_url', $filter_home_url );

		return [
			[ $home_url, $payment, $payments_webhook_url ],
			[ 'https://localhost/', $payment, null ],
			[ 'https://example.dev/', $payment, null ],
			[ 'https://example.local/', $payment, null ],
		];
	}

	/**
	 * Test get Mollie Customer ID for payment.
	 *
	 * @dataProvider get_customer_id_for_payment_provider
	 *
	 * @param int    $user_id                   Payment WordPress user ID.
	 * @param string $subscription_customer_id  Subscription Mollie customer ID.
	 * @param string $first_payment_customer_id First payment Mollie customer ID.
	 * @param bool   $expected                  Expected Mollie Customer ID.
	 *
	 * @group require-database
	 */
	public function test_get_customer_id_for_payment( $user_id, $subscription_customer_id, $first_payment_customer_id, $expected ) {
		// Customer.
		$customer = new Customer();

		$customer->set_user_id( $user_id );

		// New payment.
		$payment = new Payment();

		$payment->config_id = 1;

		$payment->set_customer( $customer );

		// Subscription.
		$subscription = new Subscription();

		$subscription->set_customer( $customer );

		$subscription->add_phase(
			new SubscriptionPhase(
				$subscription,
				new DateTimeImmutable(),
				new SubscriptionInterval( 'P30D' ),
				new Money( '10' )
			)
		);

		$payment->add_period( $subscription->new_period() );

		pronamic_pay_plugin()->payments_data_store->create( $payment );

		// Set customer ID meta.
		$payment->set_meta( 'mollie_customer_id', $first_payment_customer_id );

		$subscription->set_meta( 'mollie_customer_id', $subscription_customer_id );

		// Get customer ID for payment.
		$this->factory->fake( 'https://api.mollie.com/v2/customers/cst_8wmqcHMN4U', __DIR__ . '/../http/api-mollie-com-v2-customers-cst_8wmqcHMN4U.http' );
		$this->factory->fake( 'https://api.mollie.com/v2/customers/cst_8wmqcHMN4U_first', __DIR__ . '/../http/api-mollie-com-v2-customers-cst_8wmqcHMN4U_first.http' );
		$this->factory->fake( 'https://api.mollie.com/v2/customers/cst_8wmqcHMN4U_subscription', __DIR__ . '/../http/api-mollie-com-v2-customers-cst_8wmqcHMN4U_subscription.http' );

		$customer_id = $this->gateway->get_customer_id_for_payment( $payment );

		$this->assertEquals( $expected, $customer_id );
	}

	/**
	 * Data provider for getting Mollie Customer ID for payment.
	 *
	 * @return array
	 */
	public function get_customer_id_for_payment_provider() {
		$customer_id      = 'cst_8wmqcHMN4U';
		$cst_subscription = sprintf( '%s_subscription', $customer_id );
		$cst_first        = sprintf( '%s_first', $customer_id );

		return [
			[ null, null, null, false ],
			[ 0, null, null, false ],
			[ 10, null, null, false ],
			[ 20, null, null, false ],
			[ 21, $cst_subscription, null, $cst_subscription ],
			[ 22, $cst_subscription, $cst_first, $cst_subscription ],
		];
	}

	/**
	 * Test copy customer id to wp user.
	 *
	 * @param int    $config_id   Payment gateway ID.
	 * @param int    $user_id     WordPress user ID.
	 * @param string $customer_id Mollie Customer ID.
	 * @param bool   $expected    Expected value.
	 *
	 * @dataProvider provider_copy_customer_id_to_wp_user
	 * @group require-database
	 */
	public function test_copy_customer_id_to_wp_user( $config_id, $user_id, $customer_id, $expected ) {
		if ( $this->config_id !== $config_id ) {
			$this->set_gateway(
				[
					'id' => $config_id,
				]
			);
		}

		// New payment.
		$payment = new Payment();

		$payment->config_id = 1;

		$customer = new Customer();
		$customer->set_user_id( $user_id );

		$subscription = new Subscription();
		$subscription->set_customer( $customer );

		$subscriptions_data_store = new SubscriptionsDataStoreCPT();
		$subscriptions_data_store->update( $subscription );

		$subscription->set_meta( 'mollie_customer_id', $customer_id );

		$payment->add_subscription( $subscription );

		$this->gateway->copy_customer_id_to_wp_user( $payment );

		// Get customer ID from user meta.
		$user_customer_ids = $this->gateway->get_customer_ids_for_user( $user_id );

		$this->assertIsArray( $user_customer_ids );

		if ( is_string( $expected ) ) {
			$this->assertContains( $expected, $user_customer_ids );
		}
	}

	/**
	 * Data provider for test copying Mollie customer ID to WordPress user.
	 *
	 * @return array
	 */
	public function provider_copy_customer_id_to_wp_user() {
		return [
			// Config ID not equal to payment config ID.
			[ 0, 1, 'cst_8wmqcHMN4U', null ],

			// Valid WordPress user ID and Mollie customer ID.
			[ 1, 1, 'cst_8wmqcHMN4U', 'cst_8wmqcHMN4U' ],

			// Invalid WordPress user ID and Mollie customer ID.
			[ 1, 0, 0, false ],
			[ 1, null, null, false ],
			[ 1, true, true, false ],
			[ 1, false, false, false ],
			[ 1, '', '', false ],

			// Valid WordPress user ID and invalid Mollie customer ID.
			[ 1, 1, 0, false ],
			[ 1, 1, null, false ],
			[ 1, 1, true, false ],
			[ 1, 1, false, false ],
			[ 1, 1, '', false ],

			// Invalid WordPress user ID and valid Mollie customer ID.
			[ 1, 0, 'cst_8wmqcHMN4U', false ],
			[ 1, null, 'cst_8wmqcHMN4U', false ],
			[ 1, true, 'cst_8wmqcHMN4U', false ],
			[ 1, false, 'cst_8wmqcHMN4U', false ],
			[ 1, '', 'cst_8wmqcHMN4U', false ],
		];
	}

	/**
	 * Test that a customer to user connection failure does not abort creating a customer.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-mollie/issues/117
	 */
	public function test_create_customer_for_payment_with_connect_failure() {
		$payment = $this->get_payment_with_connect_failure();

		$client = $this->createMock( Client::class );
		$client->method( 'create_customer' )->willReturn( new MollieCustomer( 'cst_8wmqcHMN4U' ) );

		$this->set_gateway_property( 'client', $client );

		$method = new \ReflectionMethod( $this->gateway, 'create_customer_for_payment' );

		$this->assertSame( 'cst_8wmqcHMN4U', $method->invoke( $this->gateway, $payment ) );
	}

	/**
	 * Test that a customer to user connection failure does not abort a payment update.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-mollie/issues/117
	 */
	public function test_update_payment_with_connect_failure() {
		$payment = $this->get_payment_with_connect_failure();

		$this->set_gateway_property( 'profile_data_store', $this->createMock( ProfileDataStore::class ) );

		$mollie_payment = $this->createMock( MolliePayment::class );
		$mollie_payment->method( 'get_id' )->willReturn( 'tr_7UhSN1zuXS' );
		$mollie_payment->method( 'get_status' )->willReturn( 'paid' );
		$mollie_payment->method( 'get_profile_id' )->willReturn( 'pfl_QkEhN94Ba' );
		$mollie_payment->method( 'get_customer_id' )->willReturn( 'cst_8wmqcHMN4U' );
		$mollie_payment->method( 'get_links' )->willReturn( (object) [] );

		$payment->expects( $this->once() )->method( 'save' );

		$this->gateway->update_payment_from_mollie_payment( $payment, $mollie_payment );

		// Set after connecting the customer to the user.
		$this->assertSame( 'cst_8wmqcHMN4U', $payment->get_meta( 'mollie_customer_id' ) );
	}

	/**
	 * Test that a customer to user connection failure does not abort copying the customer ID to the user.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-mollie/issues/117
	 */
	public function test_copy_customer_id_to_wp_user_with_connect_failure() {
		$payment = $this->get_payment_with_connect_failure();

		$payment->config_id = $this->config_id;

		$payment->set_meta( 'mollie_customer_id', 'cst_8wmqcHMN4U' );

		$payment->add_subscription( new Subscription() );

		$this->gateway->copy_customer_id_to_wp_user( $payment );
	}

	/**
	 * Get payment for which connecting the Mollie customer to the WordPress user fails.
	 *
	 * @return Payment
	 */
	private function get_payment_with_connect_failure() {
		$customer_data_store = $this->createMock( CustomerDataStore::class );

		$customer_data_store
			->expects( $this->once() )
			->method( 'connect_mollie_customer_to_wp_user' )
			->willThrowException( new \Exception( 'Database error: foreign key constraint fails' ) );

		$this->set_gateway_property( 'customer_data_store', $customer_data_store );

		$customer = new Customer();

		$customer->set_user_id( 1 );

		$payment = $this->getMockBuilder( Payment::class )->onlyMethods( [ 'add_note', 'save' ] )->getMock();

		$payment
			->expects( $this->once() )
			->method( 'add_note' )
			->with( $this->stringContains( 'foreign key constraint fails' ) );

		$payment->set_customer( $customer );

		return $payment;
	}

	/**
	 * Set gateway property.
	 *
	 * @param string $name  Property name.
	 * @param object $value Property value.
	 */
	private function set_gateway_property( $name, $value ) {
		$property = new \ReflectionProperty( $this->gateway, $name );

		$property->setValue( $this->gateway, $value );
	}
}
