<?php

namespace SmashPig\PaymentProviders\Adyen;

use SmashPig\PaymentData\FinalStatus;
use SmashPig\PaymentData\StatusNormalizer;
use SmashPig\PaymentProviders\Adyen\Mapper\CreatePaymentResponseMapper;
use SmashPig\PaymentProviders\Responses\CreatePaymentResponse;

class GooglePayPaymentProvider extends PaymentProvider {

	/**
	 * The first shape is an initial payment with a Google Pay token. The second
	 * charges a recurring installment against a saved token.
	 *
	 * @param array{
	 *     payment_token: string,
	 *     amount: float|int|string,
	 *     currency: string,
	 *     order_id: string,
	 *     recurring?: bool|int|string,
	 *     recurring_model?: string,
	 *     email?: string,
	 *     user_ip?: string,
	 *     full_name?: string,
	 *     first_name?: string,
	 *     last_name?: string,
	 *     street_address?: string,
	 *     supplemental_address_1?: string,
	 *     city?: string,
	 *     state_province?: string,
	 *     postal_code?: string,
	 *     country?: string
	 * }|array{
	 *     recurring_payment_token: string,
	 *     processor_contact_id: string,
	 *     amount: float|int|string,
	 *     currency: string,
	 *     order_id: string,
	 *     email?: string,
	 *     user_ip?: string,
	 *     full_name?: string,
	 *     first_name?: string,
	 *     last_name?: string,
	 *     street_address?: string,
	 *     supplemental_address_1?: string,
	 *     city?: string,
	 *     state_province?: string,
	 *     postal_code?: string,
	 *     country?: string
	 * } $params
	 * @return CreatePaymentResponse
	 */
	public function createPayment( array $params ): CreatePaymentResponse {
		if ( !empty( $params['recurring_payment_token'] ) && !empty( $params['processor_contact_id'] ) ) {
			return $this->createRecurringPaymentWithShopperReference( $params );
		}
		$rawResponse = $this->api->createGooglePayPayment( $params );
		$response = new CreatePaymentResponse();
		$response->setRawResponse( $rawResponse );

		$this->mapStatus(
			$response,
			$rawResponse,
			new ApprovalNeededCreatePaymentStatus(),
			$rawResponse['resultCode'] ?? null
		);
		( new CreatePaymentResponseMapper() )->mapGatewayTxnIdAndErrors( $response, $rawResponse );
		$this->mapSuspectedFraud( $response, $rawResponse );
		// additionalData has the recurring details
		if ( isset( $rawResponse['additionalData'] ) ) {
			$this->mapAdditionalData( $rawResponse['additionalData'], $response );
		}

		return $response;
	}

	/**
	 * This method should never be called, since Google Pay does not include any flow in
	 * which the user is redirected to an external site and then returns to ours. (That's
	 * where a payment details status normalizer would be used.)
	 *
	 * {@inheritDoc}
	 * @see \SmashPig\PaymentProviders\Adyen\PaymentProvider::getPaymentDetailsStatusNormalizer()
	 */
	protected function getPaymentDetailsStatusNormalizer(): StatusNormalizer {
		throw new \BadMethodCallException( 'No payment details status normalizer for Google Pay.' );
	}

	protected function getPaymentDetailsSuccessfulStatuses(): array {
		return [ FinalStatus::PENDING_POKE, FinalStatus::COMPLETE ];
	}
}
