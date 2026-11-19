<?php

namespace SmashPig\PaymentProviders\dlocal;

use SmashPig\Core\ApiException;
use SmashPig\PaymentProviders\IPaymentProvider;
use SmashPig\PaymentProviders\Responses\CreatePaymentResponse;

class HostedPaymentProvider extends PaymentProvider implements IPaymentProvider {

	protected array $countriesNeedingFiscalNumber = [
		'AR',
		'BR',
	];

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
	 * India recurring (payment_submethod 'upi' or 'paytmwallet' with recurring)
	 * reads inr_subscription_frequency ('ONDEMAND', the default, or 'MONTH') and
	 * inr_subscription_months. codi_use_qr_code selects the CoDi QR code method.
	 * BankTransferPaymentProvider fills these three in from its constructor.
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
	 *     inr_subscription_frequency?: string,
	 *     inr_subscription_months?: int,
	 *     codi_use_qr_code?: bool,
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
		try {
			// add placeholder params here for countries that need them
			$this->addPlaceholderCreateHostedPaymentParams( $params );
			$this->validateCreateHostedPaymentParams( $params );
			// if recurring pix
			if ( $this->isPixRecurring( $params ) ) {
				$rawResponse = $this->api->pixEnrollment( $params );
			} elseif ( !empty( $params['upi_id'] ) ) {
				// if upi_id exist, means direct UPI bank transfer needs to verify it first
				$rawResponse = $this->api->verifyUpiId( $params );
				// if valid upi, then collect
				if ( $rawResponse['status'] === BankTransferPaymentProvider::UPI_ID_VERIFY_STATUS_VERIFIED ) {
					$rawResponse = $this->api->collectDirectBankTransfer( $params );
				}
			} elseif ( empty( $params['recurring_payment_token'] ) ) {
				$rawResponse = $this->api->redirectHostedPayment( $params );
			} else {
				// subsequent recurring will contain the token
				$rawResponse = $this->api->createPaymentFromToken( $params );
			}
			return DlocalCreatePaymentResponseFactory::fromRawResponse( $rawResponse );
		} catch ( ValidationException $validationException ) {
			$response = new CreatePaymentResponse();
			self::handleValidationException( $response, $validationException->getData() );
			return $response;
		} catch ( ApiException $apiException ) {
			return DlocalCreatePaymentResponseFactory::fromErrorResponse( $apiException->getRawErrors() );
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
	public static function isPixRecurring( array $params ): bool {
		$submethod = $params['payment_submethod'] ?? '';
		$isRecurring = ( !empty( $params['recurring'] ) || !empty( $params['recurring_payment_token'] ) );
		return $isRecurring && $submethod == 'pix';
	}

	/**
	 * Check for the following required params
	 * 'amount'
	 * 'order_id'
	 * 'currency'
	 * 'first_name'
	 * 'last_name'
	 * 'email'
	 * 'fiscal_number'
	 * 'country',
	 * @throws ValidationException
	 */
	private function validateCreateHostedPaymentParams( $params ): void {
		$requiredFields = [
			'amount',
			'currency',
			'country',
			'order_id',
			'first_name',
			'last_name',
			'email',
		];

		if ( !empty( $params['country'] ) && in_array( $params['country'], $this->countriesNeedingFiscalNumber, true ) ) {
			$requiredFields[] = 'fiscal_number';
		}

		self::checkFields( $requiredFields, $params );
	}

}
