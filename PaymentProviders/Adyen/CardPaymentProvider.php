<?php

namespace SmashPig\PaymentProviders\Adyen;

use SmashPig\Core\Logging\Logger;
use SmashPig\PaymentData\FinalStatus;
use SmashPig\PaymentData\StatusNormalizer;
use SmashPig\PaymentProviders\Adyen\Mapper\CreatePaymentResponseMapper;
use SmashPig\PaymentProviders\Responses\CreatePaymentResponse;

class CardPaymentProvider extends PaymentProvider {

	/**
	 * Request authorization of a credit card payment
	 *
	 * The first shape is a payment from encrypted card details, where
	 * encrypted_payment_data and browser_info hold the subkeys sent by the
	 * Checkout UI. To trigger 3D Secure on a card that has it enabled, set
	 * return_url and browser_info. Set recurring to store the card for later
	 * charges, and recurring_model to 'CardOnFile' for speculative tokenization
	 * (the default is 'Subscription').
	 *
	 * The second shape charges a recurring installment against a saved token.
	 *
	 * @param array{
	 *     encrypted_payment_data: array<string, mixed>,
	 *     amount: float|int|string,
	 *     currency: string,
	 *     order_id: string,
	 *     return_url?: string,
	 *     browser_info?: array<string, mixed>,
	 *     description?: string,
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
		if ( !empty( $params['encrypted_payment_data'] ) ) {
			return $this->createPaymentFromEncryptedDetails( $params );
		} elseif ( !empty( $params['recurring_payment_token'] ) && !empty( $params['processor_contact_id'] ) ) {
			return $this->createRecurringPaymentWithShopperReference( $params );
		} else {
			throw new \RuntimeException(
				'Authorization needs either encrypted_payment_data, or both ' .
				'recurring_payment_token and processor_contact_id'
			);
		}
	}

	protected function getPaymentDetailsStatusNormalizer(): StatusNormalizer {
		return new ApprovalNeededCreatePaymentStatus();
	}

	protected function getPaymentDetailsSuccessfulStatuses(): array {
		return [ FinalStatus::PENDING_POKE, FinalStatus::COMPLETE ];
	}

	/**
	 * @param array $params
	 * @return CreatePaymentResponse
	 * @throws \SmashPig\Core\ApiException
	 */
	protected function createPaymentFromEncryptedDetails( array $params ): CreatePaymentResponse {
		$rawResponse = $this->api->createPaymentFromEncryptedDetails(
			$params
		);
		$response = new CreatePaymentResponse();
		$response->setRawResponse( $rawResponse );
		( new CreatePaymentResponseMapper() )->mapGatewayTxnIdAndErrors( $response, $rawResponse );

		$rawStatus = $rawResponse['resultCode'] ?? null;
		$this->mapStatus(
			$response,
			$rawResponse,
			new ApprovalNeededCreatePaymentStatus(),
			$rawStatus
		);
		$this->mapSuspectedFraud( $response, $rawResponse );
		if ( $rawStatus === 'RedirectShopper' ) {
			$response->setRedirectUrl( $rawResponse['action']['url'] )
				->setRedirectData( $rawResponse['action']['data'] );
		} else {
			if ( isset( $rawResponse['additionalData'] ) ) {
				$this->mapAdditionalData( $rawResponse['additionalData'], $response );
			} elseif ( !$response->hasErrors() ) {
				// We expect additionalData on responses with no errors and no redirect
				Logger::warning(
					'additionalData missing from Adyen createPayment response, so ' .
					'no risk score for avs and cvv',
					$rawResponse
				);
			}
		}

		return $response;
	}

}
