<?php

namespace SmashPig\PaymentProviders\Adyen;

use Psr\Log\LogLevel;
use SmashPig\Core\PaymentError;
use SmashPig\PaymentData\ErrorCode;
use SmashPig\PaymentData\FinalStatus;
use SmashPig\PaymentData\StatusNormalizer;
use SmashPig\PaymentProviders\Adyen\Mapper\CreatePaymentResponseMapper;
use SmashPig\PaymentProviders\Responses\CreatePaymentResponse;

class BankTransferPaymentProvider extends PaymentProvider {

	/**
	 * Create a Bank Transfer payment for blik or onlineBanking_CZ for one-time, with
	 * Adyen Checkout OR initial payments will be type SEPA Direct Debit or iDEAL. iDEAL
	 * is coded as SEPA Direct Debit for subsequent recurring
	 * https://docs.adyen.com/payment-methods/ideal/web-component
	 * https://docs.adyen.com/payment-methods/online-banking-czech-republic/web-component
	 * https://docs.adyen.com/payment-methods/blik/web-component
	 *
	 * Which flow is used depends on the keys set, checked in this order:
	 * 1. payment_submethod 'ach' with bank account details: a new ACH direct debit.
	 * 2. payment_submethod 'ach' with recurring_payment_token: an ACH recurring
	 *    charge. manual_capture must be supplied, since it is read unguarded.
	 * 3. recurring_payment_token: a SEPA direct debit recurring charge.
	 * 4. issuer_id, or payment_submethod 'rtbt_ideal': a bank transfer through
	 *    Checkout (iDEAL for NL, online banking for CZ, BLIK for PL).
	 * 5. iban: a SEPA direct debit payment.
	 * Set recurring on flows 1, 4 and 5 to store the payment method, and
	 * recurring_model to 'CardOnFile' for speculative tokenization.
	 *
	 * @param array{
	 *     payment_submethod: 'ach',
	 *     bank_account_number: string,
	 *     bank_account_type: string,
	 *     bank_location_id: string,
	 *     full_name: string,
	 *     amount: float|int|string,
	 *     currency: string,
	 *     order_id: string,
	 *     account_holder_type?: string,
	 *     recurring?: bool|int|string,
	 *     recurring_model?: string,
	 *     email?: string,
	 *     user_ip?: string,
	 *     first_name?: string,
	 *     last_name?: string,
	 *     street_address?: string,
	 *     supplemental_address_1?: string,
	 *     city?: string,
	 *     state_province?: string,
	 *     postal_code?: string,
	 *     country?: string
	 * }|array{
	 *     payment_submethod: 'ach',
	 *     recurring_payment_token: string,
	 *     processor_contact_id: string,
	 *     manual_capture: bool,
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
	 * }|array{
	 *     recurring_payment_token: string,
	 *     processor_contact_id: string,
	 *     amount: float|int|string,
	 *     currency: string,
	 *     order_id: string,
	 *     payment_submethod?: string,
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
	 *     country: 'NL'|'CZ'|'PL',
	 *     amount: float|int|string,
	 *     currency: string,
	 *     order_id: string,
	 *     return_url: string,
	 *     issuer_id?: string,
	 *     payment_submethod?: string,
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
	 *     postal_code?: string
	 * }|array{
	 *     iban: string,
	 *     full_name: string,
	 *     amount: float|int|string,
	 *     currency: string,
	 *     order_id: string,
	 *     payment_submethod?: string,
	 *     recurring?: bool|int|string,
	 *     recurring_model?: string,
	 *     email?: string,
	 *     user_ip?: string,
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
			if ( $submethod === 'ach' ) {
				return $this->createACHPayment( $params );
			}
			if ( !empty( $params['recurring_payment_token'] ) ) {
				// subsequent recurring will have recurring_payment_token as storedPaymentMethodId,
				// which is the pspReference from the RECURRING_CONTRACT webhook
				$params['payment_method'] = 'sepadirectdebit';
				$params['manual_capture'] = false;
				$rawResponse = $this->api->createPaymentFromToken( $params );
				$recurringTokenDelayed = false;
			} elseif ( isset( $params['issuer_id'] ) || $submethod === 'rtbt_ideal' ) {
				// one time and initial CZ online banking will have an issuer_id set
				// for iDEAL 2.0 just send payment_submethod=rtbt_ideal
				$rawResponse = $this->api->createBankTransferPaymentFromCheckout( $params );
				$recurringTokenDelayed = true;
			} elseif ( !empty( $params['iban'] ) ) {
				// The IBAN of the bank account for SEPA, do not encrypt
				$rawResponse = $this->api->createSEPABankTransferPayment( $params );
				$recurringTokenDelayed = true;
			} else {
				$response->setSuccessful( false );
				$response->setStatus( FinalStatus::FAILED );
				$response->addErrors( [
					new PaymentError(
						ErrorCode::VALIDATION,
						'Bad parameters: need to either set payment_submethod to ach or rtbt_ideal, or set one of ' .
						'recurring_payment_token, iban, or issuer_id.',
						LogLevel::ERROR
					)
				] );
				return $response;
			}
			$response->setRawResponse( $rawResponse );
			$rawStatus = $rawResponse['resultCode'];
			// When we are creating an initial recurring bank transfer payment, we do not get
			// the recurring token on the createPayment response so we can't call the payment
			// complete. For these payments the initial successful response should be pending.
			if ( $recurringTokenDelayed && !empty( $params['recurring'] ) ) {
				$statusMapper = new DelayedTokenStatus();
			} else {
				$statusMapper = new CreatePaymentStatus();
			}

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

	protected function createACHPayment( array $params ): CreatePaymentResponse {
		if ( !empty( $params['recurring_payment_token'] ) ) {
			$params['payment_method'] = 'ach';
			$rawResponse = $this->api->createPaymentFromToken( $params );
		} else {
			$rawResponse = $this->api->createACHDirectDebitPayment( $params );
		}
		$response = new CreatePaymentResponse();
		$response->setRawResponse( $rawResponse );

		$this->mapStatus(
			$response,
			$rawResponse,
			new ApprovalNeededCreatePaymentStatus(),
			$rawResponse['resultCode'] ?? null
		);
		( new CreatePaymentResponseMapper() )->mapGatewayTxnIdAndErrors( $response, $rawResponse );
		// additionalData has the recurring details
		if ( isset( $rawResponse['additionalData'] ) ) {
			$this->mapAdditionalData( $rawResponse['additionalData'], $response );
		}

		return $response;
	}

	protected function getPaymentDetailsStatusNormalizer(): StatusNormalizer {
		return new RedirectedPaymentStatus();
	}

	protected function getPaymentDetailsSuccessfulStatuses(): array {
		return [ FinalStatus::PENDING, FinalStatus::PENDING_POKE, FinalStatus::COMPLETE ];
	}
}
