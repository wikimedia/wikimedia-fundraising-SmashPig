<?php

namespace SmashPig\PaymentProviders\Adyen;

use Psr\Log\LogLevel;
use SmashPig\Core\PaymentError;
use SmashPig\Core\ValidationError;
use SmashPig\PaymentData\ErrorCode;
use SmashPig\PaymentData\FinalStatus;
use SmashPig\PaymentData\StatusNormalizer;
use SmashPig\PaymentProviders\Adyen\Mapper\CreatePaymentResponseMapper;
use SmashPig\PaymentProviders\Responses\CreatePaymentResponse;

class EWalletPaymentProvider extends PaymentProvider {

	/**
	 * Create an e-wallet payment.
	 * Initially only Vipps is supported
	 * https://docs.adyen.com/payment-methods/vipps/web-component
	 *
	 * payment_submethod must currently be 'vipps', with currency 'NOK'.
	 *
	 * @param array{
	 *     payment_submethod: string,
	 *     amount: float|int|string,
	 *     currency: string,
	 *     order_id: string,
	 *     return_url: string,
	 *     description?: string,
	 *     phone?: string,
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
	 * @throws \SmashPig\Core\ApiException
	 */
	public function createPayment( array $params ): CreatePaymentResponse {
		$response = new CreatePaymentResponse();
		try {
			$submethod = $params['payment_submethod'] ?? null;
			$validationErrors = $this->validateParams( $submethod, $params );
			if ( !empty( $validationErrors ) ) {
				$response->setSuccessful( false );
				$response->setStatus( FinalStatus::FAILED );
				foreach ( $validationErrors as $error ) {
					$response->addValidationError( $error );
				}
				return $response;
			}
			$rawResponse = $this->api->createEWalletPaymentFromCheckout( $params );

			$response->setRawResponse( $rawResponse );
			$rawStatus = $rawResponse['resultCode'];
			$statusMapper = new CreatePaymentStatus();

			$this->mapStatus(
				$response,
				$rawResponse,
				$statusMapper,
				$rawStatus,
				[ FinalStatus::PENDING, FinalStatus::COMPLETE ]
			);

			if ( $rawStatus === 'RedirectShopper' ) {
				$response->setRedirectUrl( $rawResponse['action']['url'] );
			}
			( new CreatePaymentResponseMapper() )->mapGatewayTxnIdAndErrors( $response, $rawResponse );
			if ( isset( $rawResponse['additionalData'] ) ) {
				$this->mapAdditionalData( $rawResponse['additionalData'], $response );
			}
		} catch ( \Exception $ex ) {
			$response->setSuccessful( false );
			$response->setStatus( FinalStatus::FAILED );
			$response->addErrors(
				new PaymentError(
					ErrorCode::UNKNOWN,
					$ex->getMessage(),
					LogLevel::INFO
				)
			);
		}
		return $response;
	}

	protected function getPaymentDetailsStatusNormalizer(): StatusNormalizer {
		return new ApprovalNeededCreatePaymentStatus();
	}

	protected function getPaymentDetailsSuccessfulStatuses(): array {
		return [ FinalStatus::PENDING_POKE, FinalStatus::COMPLETE ];
	}

	protected function validateParams( ?string $submethod, array $params ): array {
		$errors = [];
		switch ( $submethod ) {
			case 'vipps':
				if ( ( $params['currency'] ?? '' ) !== 'NOK' ) {
					$errors[] = new ValidationError(
						'currency', null, [],
						"Missing or unsupported currency '{$params['currency']}'"
					);
				}
				break;
			default:
				$errors[] = new ValidationError(
					'payment_submethod', null, [],
					"Unsupported or missing payment_submethod '$submethod'"
				);
				break;
		}
		return $errors;
	}
}
