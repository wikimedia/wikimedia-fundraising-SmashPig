<?php

namespace SmashPig\PaymentProviders\dlocal;

use SmashPig\Core\ApiException;
use SmashPig\PaymentProviders\IPaymentProvider;
use SmashPig\PaymentProviders\Responses\ApprovePaymentResponse;
use SmashPig\PaymentProviders\Responses\CreatePaymentResponse;

class CardPaymentProvider extends PaymentProvider implements IPaymentProvider {

	/**
	 * The first shape authorizes a payment with a card token. Set recurring to
	 * save the card, and use_3d_secure to true to force 3D Secure.
	 *
	 * The second shape charges a saved card and captures it immediately. The
	 * country sent to dlocal is derived from currency.
	 *
	 * fiscal_number is required for AR and BR. For MX, PE, IN and ZA a placeholder
	 * is filled in when it is empty.
	 *
	 * @param array{
	 *     payment_token: string,
	 *     amount: float|int|string,
	 *     currency: string,
	 *     country: string,
	 *     order_id: string,
	 *     first_name: string,
	 *     last_name: string,
	 *     email: string,
	 *     fiscal_number?: string,
	 *     recurring?: bool|int|string,
	 *     use_3d_secure?: bool,
	 *     payment_submethod?: string,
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
	 * }|array{
	 *     recurring_payment_token: string,
	 *     amount: float|int|string,
	 *     currency: string,
	 *     country: string,
	 *     order_id: string,
	 *     first_name: string,
	 *     last_name: string,
	 *     email: string,
	 *     fiscal_number?: string,
	 *     payment_submethod?: string,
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
	 */
	public function createPayment( array $params ): CreatePaymentResponse {
		try {
			// Ensure placeholder fiscal_number is set for SA transactions
			$this->addPlaceholderCreateHostedPaymentParams( $params );
			$this->validateCreatePaymentParams( $params );
			if ( !empty( $params['recurring_payment_token'] ) ) {
				$rawResponse = $this->api->makeRecurringCardPayment( $params );
			} else {
				$rawResponse = $this->api->cardAuthorizePayment( $params );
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
	 * Capture an authorized payment
	 *
	 * Omit amount to capture the full authorized amount.
	 *
	 * @param array{
	 *     gateway_txn_id: string,
	 *     amount?: float|int|string,
	 *     currency?: string,
	 *     order_id?: string
	 * } $params
	 * @return ApprovePaymentResponse
	 */
	public function approvePayment( array $params ): ApprovePaymentResponse {
		try {
			$this->validateApprovePaymentParams( $params );
			$rawResponse = $this->api->capturePayment( $params );
			return DlocalApprovePaymentResponseFactory::fromRawResponse( $rawResponse );
		} catch ( ValidationException $validationException ) {
			$response = new ApprovePaymentResponse();
			self::handleValidationException( $response, $validationException->getData() );
			return $response;
		} catch ( ApiException $apiException ) {
			return DlocalApprovePaymentResponseFactory::fromErrorResponse( $apiException->getRawErrors() );
		}
	}

	/**
	 * @param array $params
	 * Need check for the following required params
	 * 'payment_token'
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
	private function validateCreatePaymentParams( array $params ): void {
		if ( empty( $params['payment_token'] ) && empty( $params['recurring_payment_token'] ) ) {
			$invalidFields = [
				'payment_token' => 'required'
			];
			throw new ValidationException( "Invalid input", $invalidFields );
		}
		$requiredFields = [
			'amount',
			'currency',
			'country',
			'order_id',
			'first_name',
			'last_name',
			'email'
		];
		$requireFiscalNumberCountries = [ 'AR', 'BR' ];

		if ( isset( $params['country'] ) && in_array( $params['country'], $requireFiscalNumberCountries ) ) {
			$requiredFields[] = 'fiscal_number';
		}

		self::checkFields( $requiredFields, $params );
	}

	/**
	 * Confirm required parameters are set.
	 *
	 * 'gateway_txn_id' - Required
	 *
	 * @param array $params
	 * @return void
	 * @throws ValidationException
	 */
	protected function validateApprovePaymentParams( array $params ): void {
		$requiredFields = [ 'gateway_txn_id' ];
		self::checkFields( $requiredFields, $params );
	}

}
