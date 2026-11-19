<?php

namespace SmashPig\PaymentProviders\Adyen;

use SmashPig\PaymentData\StatusNormalizer;
use SmashPig\PaymentProviders\Adyen\Mapper\CreatePaymentResponseMapper;
use SmashPig\PaymentProviders\Responses\CreatePaymentResponse;

class ApplePayPaymentProvider extends PaymentProvider {

	/**
	 * @var array
	 */
	private $sessionDomains;
	private $merchantIdentifier;
	private $displayName;
	private $domainName;
	private $certificatePath;
	private $certificatePassword;

	/**
	 * The Apple Pay keys are only needed when we use our own Apple Pay
	 * merchant certificate to create sessions; see createPaymentSession.
	 *
	 * @param array{
	 *     'cache-parameters': array{'key-base': string, duration: int},
	 *     'merchant-identifier'?: string,
	 *     'display-name'?: string,
	 *     'domain-name'?: string,
	 *     'certificate-path'?: string,
	 *     'certificate-password'?: string,
	 *     'session-domains'?: string[]
	 * } $options
	 */
	public function __construct( array $options ) {
		parent::__construct( $options );
		$this->merchantIdentifier = $options['merchant-identifier'] ?? null;
		$this->displayName = $options['display-name'] ?? null;
		$this->domainName = $options['domain-name'] ?? null;
		$this->certificatePath = $options['certificate-path'] ?? null;
		$this->certificatePassword = $options['certificate-password'] ?? null;
		$this->sessionDomains = $options['session-domains'] ?? [];
	}

	/**
	 * The first shape is an initial payment with an Apple Pay token. The second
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
		$rawResponse = $this->api->createApplePayPayment( $params );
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
	 * This method should never be called, since Apple Pay does not include any flow in
	 * which the user is redirected to an external site and then returns to ours. (That's
	 * where a payment details status normalizer would be used.)
	 *
	 * {@inheritDoc}
	 * @see \SmashPig\PaymentProviders\Adyen\PaymentProvider::getPaymentDetailsStatusNormalizer()
	 */
	protected function getPaymentDetailsStatusNormalizer(): StatusNormalizer {
		throw new \BadMethodCallException( 'No payment details status normalizer for Apple Pay.' );
	}

	protected function getPaymentDetailsSuccessfulStatuses(): array {
		throw new \BadMethodCallException( 'Unexpected getPaymentDetails call for Apple Pay.' );
	}

	/**
	 * Any of the optional keys that are missing are filled in from the
	 * constructor options. validation_url must be on one of the configured
	 * session-domains.
	 *
	 * @param array{
	 *     validation_url: string,
	 *     merchant_identifier?: string,
	 *     display_name?: string,
	 *     domain_name?: string,
	 *     certificate_path?: string,
	 *     certificate_password?: string
	 * } $params
	 * @return array The session array from Apple, to be passed verbatim to the client
	 */
	public function createPaymentSession( array $params ): array {
		$params += [
			'merchant_identifier' => $this->merchantIdentifier,
			'display_name' => $this->displayName,
			'domain_name' => $this->domainName,
			'certificate_path' => $this->certificatePath,
			'certificate_password' => $this->certificatePassword
		];
		$this->validateParameters( $params );

		// We don't wrap this in any standardized Response object.
		// Partly out of laziness, but partly because Apple wants
		// the entire session array to be returned verbatim to the
		// onValidateMerchant completion function.
		return $this->api->createApplePaySession( $params );
	}

	protected function validateParameters( array $params ) {
		if (
			empty( $params['merchant_identifier'] ) ||
			empty( $params['display_name'] ) ||
			empty( $params['domain_name'] ) ||
			empty( $params['certificate_path'] ) ||
			empty( $params['validation_url'] )
			// It's possible that certificate_password can be blank
		) {
			throw new \RuntimeException(
				'Creating an Apple Pay session requires a merchant identifier, display ' .
				'name, domain name, validation url and certificate path to be provided ' .
				'either in config (the constructor-parameters under payment-provider/' .
				'apple) or in the $params argument to createPaymentSession.'
			);
		}
		$validationDomain = parse_url( $params['validation_url'], PHP_URL_HOST );
		if ( !in_array( $validationDomain, $this->sessionDomains ) ) {
			throw new \UnexpectedValueException(
				"Shenanigans! validation_url {$params['validation_url']} is not on an " .
				'allowed domain, or domains are missing under configuration key ' .
				'payment-provider/apple/constructor-parameters/session-domains.'
			);
		}
	}
}
