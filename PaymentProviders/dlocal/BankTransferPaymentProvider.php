<?php

namespace SmashPig\PaymentProviders\dlocal;

use SmashPig\Core\ApiException;
use SmashPig\PaymentProviders\Responses\CreatePaymentResponse;

class BankTransferPaymentProvider extends HostedPaymentProvider {

	/**
	 * @var string
	 */
	public const SUBSCRIPTION_FREQUENCY_UNIT_ONDEMAND = 'ONDEMAND';
	/**
	 * @var string
	 */
	public const SUBSCRIPTION_FREQUENCY_UNIT_MONTHLY = 'MONTH';
	/**
	 * @var string
	 */
	public const UPI_ID_VERIFY_STATUS_VERIFIED = 'VERIFIED';

	/**
	 * Should be set to one of the two SUBSCRIPTION_FREQUENCY_UNIT_* values
	 * 'ONDEMAND' has fewer limitations for prenotify compared with 'MONTH'
	 * (allows sending a retry in the same month, since needs 2 days to process).
	 * HostedPaymentApiRequestMapper uses ONDEMAND by default if not set.
	 * @var string|null
	 */
	protected $indiaRecurringSubscriptionFrequency;

	/**
	 * @var int|null
	 */
	protected $indiaRecurringSubscriptionDurationInMonths;
	/**
	 * @var bool|null
	 */
	protected $codiUseQrCode;

	/**
	 * inr_subscription_frequency is one of the SUBSCRIPTION_FREQUENCY_UNIT_*
	 * values.
	 *
	 * @param array{
	 *     inr_subscription_frequency?: string,
	 *     inr_subscription_months?: int,
	 *     codi_use_qr_code?: bool
	 * }|null $params
	 */
	public function __construct( ?array $params = null ) {
		parent::__construct();
		if ( !empty( $params['inr_subscription_frequency'] ) ) {
			$this->indiaRecurringSubscriptionFrequency = $params['inr_subscription_frequency'];
		}
		if ( !empty( $params['inr_subscription_months'] ) ) {
			$this->indiaRecurringSubscriptionDurationInMonths = $params['inr_subscription_months'];
		}
		if ( !empty( $params['codi_use_qr_code'] ) ) {
			$this->codiUseQrCode = $params['codi_use_qr_code'];
		}
	}

	/**
	 * @param array{
	 *     payment_submethod?: string,
	 *     recurring?: bool|int|string,
	 *     recurring_payment_token?: string
	 * } $params
	 * @return bool
	 */
	public static function isIndiaRecurring( array $params ): bool {
		$submethod = $params['payment_submethod'] ?? '';
		$isRecurring = ( !empty( $params['recurring'] ) || !empty( $params['recurring_payment_token'] ) );
		return $isRecurring && in_array( $submethod, [ 'upi', 'paytmwallet' ] );
	}

	/**
	 * If mx use codi
	 *
	 * @param array{
	 *     payment_submethod?: string
	 * } $params
	 * @return bool
	 */
	public static function isCodi( array $params ): bool {
		$submethod = $params['payment_submethod'] ?? '';
		return $submethod === 'codi';
	}

	/**
	 * In HostedPaymentApiRequestMapper we default to ONDEMAND if the frequency is not
	 * explicitly set to MONTH in the constructor of this class.
	 *
	 * @return bool
	 */
	public function isUpiSubscriptionFrequencyMonthly() {
		return $this->indiaRecurringSubscriptionFrequency == self::SUBSCRIPTION_FREQUENCY_UNIT_MONTHLY;
	}

	/**
	 * fiscal_number is required for AR and BR. For MX, PE, IN and ZA a placeholder
	 * is filled in when it is empty.
	 *
	 * Which flow is used depends on the keys set, checked in this order:
	 * 1. payment_submethod 'pix' with recurring or recurring_payment_token: Pix
	 *    enrollment. frequency_unit 'year' makes it yearly; otherwise it is monthly.
	 * 2. upi_id: the UPI ID is verified, then a direct UPI collection is made.
	 * 3. no recurring_payment_token: a redirect (hosted) payment.
	 * 4. recurring_payment_token: a recurring charge against the saved wallet.
	 * A truthy recurring replaces description with a fixed recurring description.
	 *
	 * For India recurring (payment_submethod 'upi' or 'paytmwallet' with
	 * recurring), the subscription frequency and duration come from the
	 * constructor options. For payment_submethod 'codi', codi_use_qr_code does too.
	 *
	 * @param array{
	 *     amount: float|int|string,
	 *     currency: string,
	 *     country: string,
	 *     order_id: string,
	 *     first_name: string,
	 *     last_name: string,
	 *     email: string,
	 *     fiscal_number?: string,
	 *     payment_submethod?: string,
	 *     recurring?: bool|int|string,
	 *     recurring_payment_token?: string,
	 *     upi_id?: string,
	 *     frequency_unit?: string,
	 *     contact_id?: string,
	 *     user_ip?: string,
	 *     phone?: string,
	 *     street_address?: string,
	 *     street_number?: string,
	 *     city?: string,
	 *     state_province?: string,
	 *     postal_code?: string,
	 *     description?: string,
	 *     return_url?: string,
	 *     notification_url?: string
	 * } $params
	 * @return CreatePaymentResponse
	 * @throws ApiException
	 */
	public function createPayment( array $params ): CreatePaymentResponse {
		if ( self::isIndiaRecurring( $params ) ) {
			$params['inr_subscription_frequency'] = $this->indiaRecurringSubscriptionFrequency;
			$params['inr_subscription_months'] = $this->indiaRecurringSubscriptionDurationInMonths;
		}
		if ( self::isCodi( $params ) ) {
			$params['codi_use_qr_code'] = $this->codiUseQrCode;
		}
		return parent::createPayment( $params );
	}
}
