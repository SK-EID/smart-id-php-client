<?php

/*-
 * #%L
 * Smart ID sample PHP client
 * %%
 * Copyright (C) 2018 - 2026 SK ID Solutions AS
 * %%
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 * #L%
 */

declare(strict_types=1);

namespace Sk\SmartId\Validation;

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PublicKey as RSAPublicKey;
use phpseclib3\File\X509;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sk\SmartId\Enum\CertificateLevel;
use Sk\SmartId\Enum\FlowType;
use Sk\SmartId\Enum\SchemeName;
use Sk\SmartId\Exception\SmartIdException;
use Sk\SmartId\Exception\ValidationException;
use Sk\SmartId\Model\AuthenticationIdentity;
use Sk\SmartId\Session\SessionCertificate;
use Sk\SmartId\Session\SessionSignature;
use Sk\SmartId\Session\SessionStatus;
use Sk\SmartId\Util\Base64Url;

class AuthenticationResponseValidator
{
    /** OID for SK Smart-ID Qualified certificate policy */
    private const POLICY_OID_QUALIFIED = '1.3.6.1.4.1.10015.17.2';

    /** OID for SK Smart-ID Non-Qualified certificate policy */
    private const POLICY_OID_NON_QUALIFIED = '1.3.6.1.4.1.10015.17.1';

    /** OID for EU Qualified Certificate Policy for electronic signatures */
    private const POLICY_OID_EU_QCP = '0.4.0.2042.1.2';

    /** OID for EU Normalized Certificate Policy, carried by Non-Qualified Smart-ID certificates */
    private const POLICY_OID_EU_NCP = '0.4.0.2042.1.1';

    /** OID for Smart-ID authentication Extended Key Usage (April 2025+) */
    private const EKU_OID_SMART_ID_AUTH = '1.3.6.1.4.1.62306.5.7.0';

    /** OID for TLS Web Client Authentication Extended Key Usage */
    private const EKU_OID_CLIENT_AUTH = '1.3.6.1.5.5.7.3.2';

    /** Name that OpenSSL prints for the TLS Web Client Authentication Extended Key Usage */
    private const EKU_NAME_CLIENT_AUTH = 'TLS Web Client Authentication';

    /** Minimum length of the Base64-encoded signature.serverRandom */
    private const SERVER_RANDOM_MIN_LENGTH = 24;

    /** OID for id-pda-dateOfBirth attribute */
    private const DOB_ATTRIBUTE_OID = '1.3.6.1.5.5.7.9.1';

    private readonly LoggerInterface $logger;

    /** @var string[] PEM-encoded CA certificates */
    private array $trustedCaCertificates = [];

    /** @var string[] File paths to trusted CA certificate files */
    private array $trustedCaCertificateFiles = [];

    private ?OcspCertificateRevocationChecker $ocspChecker;

    public function __construct(?LoggerInterface $logger = null, ?OcspCertificateRevocationChecker $ocspChecker = null)
    {
        $this->logger = $logger ?? new NullLogger();
        $this->ocspChecker = $ocspChecker;
    }

    /**
     * @return string[]
     */
    public function getTrustedCaCertificates(): array
    {
        return $this->trustedCaCertificates;
    }

    /**
     * @param string[] $certificates Array of PEM-encoded CA certificates
     */
    public function setTrustedCaCertificates(array $certificates): self
    {
        $this->trustedCaCertificates = $certificates;

        return $this;
    }

    /**
     * @param string[] $files Array of file paths to trusted CA certificate files
     */
    public function setTrustedCaCertificateFiles(array $files): self
    {
        $this->trustedCaCertificateFiles = $files;

        return $this;
    }

    public function addTrustedCaCertificate(string $certificate): self
    {
        $this->trustedCaCertificates[] = $certificate;

        return $this;
    }


    /**
     * Verify session secret for Web2App/App2App flows.
     * validate() runs this check itself for those flows when it is given the sessionSecret and the
     * sessionSecretDigest, and rejects the response when either is missing.
     *
     * Verifies that SHA-256(Base64Decode(sessionSecret)) encoded as Base64URL
     * matches the sessionSecretDigest parameter from the callback URL.
     *
     * @param string $sessionSecret The sessionSecret from the initial session response (Base64-encoded)
     * @param string $sessionSecretDigest The sessionSecretDigest from the callback URL
     * @throws ValidationException if the digest does not match
     */
    public function verifySessionSecret(string $sessionSecret, string $sessionSecretDigest): void
    {
        $decoded = base64_decode($sessionSecret, true);
        if ($decoded === false) {
            throw new ValidationException('Failed to Base64-decode sessionSecret');
        }

        $hash = hash('sha256', $decoded, true);
        $expected = Base64Url::encode($hash);

        if (!hash_equals($expected, $sessionSecretDigest)) {
            throw new ValidationException(
                'sessionSecretDigest from callback URL does not match SHA-256 of sessionSecret',
            );
        }
    }

    /**
     * Verify user challenge for Web2App/App2App authentication flows.
     * validate() runs this check itself for those flows when it is given the userChallengeVerifier,
     * and rejects the response when the verifier is missing.
     *
     * Verifies that SHA-256(userChallengeVerifier) encoded as Base64URL
     * matches the signature.userChallenge from the session response.
     *
     * @param string $userChallengeVerifier The userChallengeVerifier from the callback URL
     * @param string $userChallengeFromResponse The signature.userChallenge from the session status response
     * @throws ValidationException if the values do not match
     */
    public function verifyUserChallenge(string $userChallengeVerifier, string $userChallengeFromResponse): void
    {
        $hash = hash('sha256', $userChallengeVerifier, true);
        $expected = Base64Url::encode($hash);

        if (!hash_equals($expected, $userChallengeFromResponse)) {
            throw new ValidationException(
                'userChallenge from session response does not match SHA-256 of userChallengeVerifier from callback URL',
            );
        }
    }

    /**
     * @param string $rpChallenge Base64-encoded RP challenge sent in the initial request
     * @param string $relyingPartyName Relying Party name as sent in the initial request
     * @param string $interactionsBase64 Base64-encoded interactions JSON as sent in the initial request
     * @param string|null $initialCallbackUrl Callback URL if Web2App flow was used, null otherwise
     * @param string|null $brokeredRpName Brokered RP name if acting as broker, null otherwise
     * @param CertificateLevel|null $requiredCertificateLevel Lowest certificate level to accept. QUALIFIED when
     *                                                         omitted or null, as in the Smart-ID API. Pass ADVANCED
     *                                                         to also accept Non-Qualified certificates
     * @param SchemeName $schemeName Scheme name for the target environment
     * @param string|null $userChallengeVerifier The userChallengeVerifier query parameter from the callback URL.
     *                                           Required when the session was completed through the Web2App or
     *                                           App2App flow, ignored for other flows
     * @param string|null $sessionSecret The sessionSecret from the initial session response (Base64-encoded).
     *                                   Required when the session was completed through the Web2App or
     *                                   App2App flow, ignored for other flows
     * @param string|null $sessionSecretDigest The sessionSecretDigest query parameter from the callback URL.
     *                                         Required when the session was completed through the Web2App or
     *                                         App2App flow, ignored for other flows
     *
     * @throws SmartIdException
     * @throws ValidationException
     */
    public function validate(
        SessionStatus $sessionStatus,
        string $rpChallenge,
        string $relyingPartyName,
        string $interactionsBase64,
        ?string $initialCallbackUrl = null,
        ?string $brokeredRpName = null,
        ?CertificateLevel $requiredCertificateLevel = null,
        SchemeName $schemeName = SchemeName::PRODUCTION,
        ?string $userChallengeVerifier = null,
        ?string $sessionSecret = null,
        ?string $sessionSecretDigest = null,
    ): AuthenticationIdentity {
        $this->logger->info('Starting authentication response validation');

        try {
            if (!$sessionStatus->isComplete()) {
                throw new ValidationException('Cannot validate incomplete session');
            }

            $result = $sessionStatus->getResult();
            if ($result === null || !$result->isOk()) {
                throw new ValidationException('Session result is not OK');
            }

            if (($result->getDocumentNumber() ?? '') === '') {
                throw new ValidationException('Document number is missing from session response');
            }

            $signatureProtocol = $sessionStatus->getSignatureProtocol();
            if ($signatureProtocol !== 'ACSP_V2') {
                throw new ValidationException(
                    sprintf('Expected signatureProtocol ACSP_V2, got: %s', $signatureProtocol ?? 'null'),
                );
            }

            $cert = $sessionStatus->getCert();
            if ($cert === null) {
                throw new ValidationException('Certificate is missing from session response');
            }

            $signature = $sessionStatus->getSignature();
            if ($signature === null) {
                throw new ValidationException('Signature is missing from session response');
            }

            if (empty($this->trustedCaCertificateFiles) && empty($this->trustedCaCertificates)) {
                throw new ValidationException('No trusted CA certificates configured');
            }

            $this->verifyCallbackBinding($signature, $sessionSecret, $sessionSecretDigest, $userChallengeVerifier);

            $reportedCertificateLevel = $this->resolveReportedCertificateLevel($cert);
            $this->verifyCertificateLevel(
                $reportedCertificateLevel,
                $requiredCertificateLevel ?? CertificateLevel::QUALIFIED,
            );

            $certPem = $cert->getPemEncodedCertificate();
            $certInfo = $this->parseCertificate($certPem);

            $this->logger->debug('Verifying certificate trust chain');
            $this->verifyCertificateTrust($certPem, $certInfo);
            $this->logger->debug('Verifying basic constraints');
            $this->verifyBasicConstraints($certInfo);
            $this->logger->debug('Verifying certificate revocation status');
            $this->verifyCertificateRevocation($cert);
            $this->logger->debug('Verifying certificate policies');
            $this->verifyCertificatePolicies($certInfo, $reportedCertificateLevel);
            $this->logger->debug('Verifying certificate purpose');
            $this->verifyCertificatePurpose($certInfo);

            $this->logger->debug('Verifying ACSP_V2 signature');
            $this->verifySignature(
                $sessionStatus,
                $rpChallenge,
                $relyingPartyName,
                $interactionsBase64,
                $initialCallbackUrl,
                $brokeredRpName,
                $schemeName,
            );

            $identity = $this->extractIdentity($certInfo, $certPem);
            $this->logger->info('Authentication response validation successful', [
                'country' => $identity->getCountry(),
            ]);

            return $identity;
        } catch (ValidationException $e) {
            $this->logger->error('Authentication response validation failed', [
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Require and verify the callback values when the session was completed through a
     * same-device flow (Web2App or App2App): the sessionSecretDigest and userChallengeVerifier
     * from the callback URL, and the sessionSecret from the initial session response.
     *
     * The sessionSecretDigest shows that the callback belongs to this session. The
     * userChallengeVerifier is handed only to the browser or app that the Smart-ID app redirects
     * to, so checking it ties the session response to the device that completed the authentication.
     * Other flows have no callback and are not affected.
     *
     * The flowType and userChallenge read here are both part of the ACSP_V2 payload,
     * so the signature check later in validate() rejects a response where either was altered.
     *
     * @throws ValidationException
     */
    private function verifyCallbackBinding(
        SessionSignature $signature,
        ?string $sessionSecret,
        ?string $sessionSecretDigest,
        ?string $userChallengeVerifier,
    ): void {
        $flowType = FlowType::fromString($signature->getFlowType() ?? '');
        if ($flowType !== FlowType::WEB2APP && $flowType !== FlowType::APP2APP) {
            return;
        }

        if (
            $sessionSecret === null || $sessionSecret === ''
            || $sessionSecretDigest === null || $sessionSecretDigest === ''
        ) {
            throw new ValidationException(
                sprintf(
                    'sessionSecret from the session response and sessionSecretDigest from the callback URL '
                    . 'are required to validate a %s flow response',
                    $flowType->value,
                ),
            );
        }

        $this->verifySessionSecret($sessionSecret, $sessionSecretDigest);

        if ($userChallengeVerifier === null || $userChallengeVerifier === '') {
            throw new ValidationException(
                sprintf(
                    'userChallengeVerifier from the callback URL is required to validate a %s flow response',
                    $flowType->value,
                ),
            );
        }

        $this->verifyUserChallenge($userChallengeVerifier, $signature->getUserChallenge() ?? '');
    }

    /**
     * @throws ValidationException
     */
    private function resolveReportedCertificateLevel(SessionCertificate $cert): CertificateLevel
    {
        $reportedLevel = CertificateLevel::tryFromString($cert->getCertificateLevel());

        if ($reportedLevel === null) {
            throw new ValidationException(
                sprintf('Unknown certificate level: %s', $cert->getCertificateLevel()),
            );
        }

        return $reportedLevel;
    }

    /**
     * @throws ValidationException
     */
    private function verifyCertificateLevel(CertificateLevel $reportedLevel, CertificateLevel $required): void
    {
        if (!$reportedLevel->meetsRequirement($required)) {
            throw new ValidationException(
                sprintf(
                    'Certificate level %s does not meet required level %s',
                    $reportedLevel->value,
                    $required->value,
                ),
            );
        }
    }

    /**
     * Parse a PEM certificate and return its parsed info array.
     *
     * @return array<string, mixed>
     * @throws ValidationException
     */
    private function parseCertificate(string $certPem): array
    {
        $certResource = openssl_x509_read($certPem);
        if ($certResource === false) {
            throw new ValidationException('Failed to parse certificate');
        }

        $certInfo = openssl_x509_parse($certResource);
        if ($certInfo === false) {
            throw new ValidationException('Failed to parse certificate information');
        }

        return $certInfo;
    }

    /**
     * @param array<string, mixed> $certInfo
     * @throws ValidationException
     */
    private function verifyCertificateTrust(string $certPem, array $certInfo): void
    {
        $now = time();
        if (isset($certInfo['validFrom_time_t']) && $certInfo['validFrom_time_t'] > $now) {
            throw new ValidationException('Certificate is not yet valid');
        }

        if (isset($certInfo['validTo_time_t']) && $certInfo['validTo_time_t'] < $now) {
            throw new ValidationException('Certificate has expired');
        }

        // Use phpseclib X509 for in-memory certificate chain validation.
        // This walks the full chain from leaf through intermediates to root
        // trust anchors without writing any data to disk.
        $x509 = new X509();
        X509::disableURLFetch();

        foreach ($this->getAllTrustedCaPems() as $caPem) {
            $x509->loadCA($caPem);
        }

        $x509->loadX509($certPem);

        if (!$x509->validateSignature()) {
            throw new ValidationException('Certificate is not signed by a trusted CA');
        }
    }

    /**
     * Verify that the end-entity certificate has appropriate basic constraints.
     * Per Smart-ID docs: end-entity certificates must either not have the Basic Constraints
     * extension, or if present, the cA boolean must be set to FALSE.
     *
     * @param array<string, mixed> $certInfo
     * @throws ValidationException
     */
    private function verifyBasicConstraints(array $certInfo): void
    {
        $basicConstraints = $certInfo['extensions']['basicConstraints'] ?? null;

        // If basicConstraints is absent, that's fine for an EE certificate
        if ($basicConstraints === null) {
            return;
        }

        // If present, CA must be FALSE
        if (stripos($basicConstraints, 'CA:TRUE') !== false) {
            throw new ValidationException(
                'End-entity certificate has CA:TRUE in Basic Constraints — this is a CA certificate, not an end-entity certificate',
            );
        }
    }

    private function verifyCertificateRevocation(SessionCertificate $cert): void
    {
        if ($this->ocspChecker === null) {
            return;
        }

        $certPem = $cert->getPemEncodedCertificate();

        $issuerPem = $this->findIssuerCertificate($certPem);
        if ($issuerPem === null) {
            throw new ValidationException(
                'Cannot perform OCSP check: no matching issuer certificate found in trusted CA store',
            );
        }

        $this->ocspChecker->checkRevocationStatus($certPem, $issuerPem);
    }

    /**
     * Find the issuer certificate for the given end-entity certificate from the trusted CA store.
     */
    private function findIssuerCertificate(string $certPem): ?string
    {
        $certResource = openssl_x509_read($certPem);
        if ($certResource === false) {
            return null;
        }

        foreach ($this->getAllTrustedCaPems() as $caCert) {
            if (openssl_x509_verify($certResource, $caCert) === 1) {
                return $caCert;
            }
        }

        return null;
    }

    /**
     * Resolve all trusted CA certificates as PEM strings,
     * reading from file paths if only file paths are configured.
     *
     * @return string[]
     */
    private function getAllTrustedCaPems(): array
    {
        if (!empty($this->trustedCaCertificates)) {
            return $this->trustedCaCertificates;
        }

        $pems = [];
        foreach ($this->trustedCaCertificateFiles as $file) {
            $content = file_get_contents($file);
            if ($content !== false) {
                $pems[] = $content;
            }
        }

        return $pems;
    }

    /**
     * Verify that the end-entity certificate belongs to the Smart-ID scheme
     * by checking Certificate Policies extension for required OIDs.
     *
     * Qualified Smart-ID certs must have:
     *   - 1.3.6.1.4.1.10015.17.2 (SK Smart-ID Qualified policy)
     *   - 0.4.0.2042.1.2 (EU QCP for qualified electronic signatures)
     *
     * Non-qualified Smart-ID certs must have:
     *   - 1.3.6.1.4.1.10015.17.1 (SK Smart-ID Non-Qualified policy)
     *
     * The certificate level reported in the session response is not covered by the ACSP_V2
     * signature, so it is only accepted when the policies of the certificate confirm it.
     *
     * @param array<string, mixed> $certInfo
     * @throws ValidationException
     */
    private function verifyCertificatePolicies(array $certInfo, CertificateLevel $reportedLevel): void
    {
        $policyOids = $this->extractCertificatePolicyOids($certInfo);

        $hasQualifiedPolicy = in_array(self::POLICY_OID_QUALIFIED, $policyOids, true);
        $hasNonQualifiedPolicy = in_array(self::POLICY_OID_NON_QUALIFIED, $policyOids, true);

        if (!$hasQualifiedPolicy && !$hasNonQualifiedPolicy) {
            throw new ValidationException(
                'Certificate does not contain Smart-ID scheme Certificate Policy OIDs '
                . '(expected ' . self::POLICY_OID_QUALIFIED . ' for Qualified or ' . self::POLICY_OID_NON_QUALIFIED . ' for Non-Qualified)',
            );
        }

        if ($hasQualifiedPolicy && !in_array(self::POLICY_OID_EU_QCP, $policyOids, true)) {
            throw new ValidationException(
                'Qualified Smart-ID certificate is missing EU QCP policy OID ' . self::POLICY_OID_EU_QCP,
            );
        }

        if (!$hasQualifiedPolicy && !in_array(self::POLICY_OID_EU_NCP, $policyOids, true)) {
            throw new ValidationException(
                'Non-Qualified Smart-ID certificate is missing EU NCP policy OID ' . self::POLICY_OID_EU_NCP,
            );
        }

        $certificateLevel = $hasQualifiedPolicy ? CertificateLevel::QUALIFIED : CertificateLevel::ADVANCED;
        if ($certificateLevel !== $reportedLevel) {
            throw new ValidationException(
                sprintf(
                    'Certificate level %s in the session response does not match the certificate, '
                    . 'whose policies identify it as %s',
                    $reportedLevel->value,
                    $certificateLevel->value,
                ),
            );
        }
    }

    /**
     * Read the policy OIDs from the Certificate Policies extension as parsed by OpenSSL,
     * which prints one "Policy: <OID>" line per policy. Returning whole OIDs lets callers
     * compare them exactly, so 1.3.6.1.4.1.10015.17.1 is not mistaken for 1.3.6.1.4.1.10015.17.10.
     *
     * @param array<string, mixed> $certInfo
     * @return string[]
     */
    private function extractCertificatePolicyOids(array $certInfo): array
    {
        $policies = $certInfo['extensions']['certificatePolicies'] ?? null;
        if (!is_string($policies)) {
            return [];
        }

        preg_match_all('/^\s*Policy:\s*([0-9]+(?:\.[0-9]+)+)\s*$/m', $policies, $matches);

        return $matches[1];
    }

    /**
     * @param array<string, mixed> $certInfo
     * @throws ValidationException
     */
    private function verifyCertificatePurpose(array $certInfo): void
    {
        // Check key usage includes digitalSignature
        $keyUsages = $this->extractExtensionEntries($certInfo, 'keyUsage');
        if (!in_array('digital signature', $keyUsages, true)) {
            throw new ValidationException('Certificate key usage does not include digitalSignature');
        }

        // Check Extended Key Usage for Smart-ID authentication
        // New certs (April 2025+): Smart-ID authentication OID 1.3.6.1.4.1.62306.5.7.0
        // Older certs: id-kp-clientAuth OID 1.3.6.1.5.5.7.3.2
        $extendedKeyUsages = $this->extractExtensionEntries($certInfo, 'extendedKeyUsage');
        $hasSmartIdAuthEku = in_array(self::EKU_OID_SMART_ID_AUTH, $extendedKeyUsages, true);
        $hasClientAuthEku = in_array(self::EKU_OID_CLIENT_AUTH, $extendedKeyUsages, true)
            || in_array(strtolower(self::EKU_NAME_CLIENT_AUTH), $extendedKeyUsages, true);

        if (!$hasSmartIdAuthEku && !$hasClientAuthEku) {
            throw new ValidationException(
                'Certificate does not have Smart-ID authentication or clientAuth Extended Key Usage',
            );
        }

        // The older certificates, identified by clientAuth, also carry keyEncipherment and dataEncipherment
        $hasEnciphermentKeyUsages = in_array('key encipherment', $keyUsages, true)
            && in_array('data encipherment', $keyUsages, true);

        if (!$hasSmartIdAuthEku && !$hasEnciphermentKeyUsages) {
            throw new ValidationException(
                'Certificate with clientAuth Extended Key Usage must also have '
                . 'keyEncipherment and dataEncipherment key usage',
            );
        }
    }

    /**
     * Read the entries of the Key Usage or Extended Key Usage extension as parsed by OpenSSL,
     * which prints a comma-separated list with a known usage as its name and any other as its OID.
     * Returning whole entries lets callers compare them exactly, so 1.3.6.1.4.1.62306.5.7.0
     * is not mistaken for 1.3.6.1.4.1.62306.5.7.0.1.
     *
     * @param array<string, mixed> $certInfo
     * @return string[] Lower-cased entries
     */
    private function extractExtensionEntries(array $certInfo, string $extension): array
    {
        $value = $certInfo['extensions'][$extension] ?? null;
        if (!is_string($value)) {
            return [];
        }

        $entries = preg_split('/[,\n]/', $value) ?: [];

        return array_map(static fn (string $entry): string => strtolower(trim($entry)), $entries);
    }

    /**
     * @throws ValidationException
     */
    private function verifySignature(
        SessionStatus $sessionStatus,
        string $rpChallenge,
        string $relyingPartyName,
        string $interactionsBase64,
        ?string $initialCallbackUrl,
        ?string $brokeredRpName,
        SchemeName $schemeName,
    ): void {
        $cert = $sessionStatus->getCert();
        $signature = $sessionStatus->getSignature();

        if ($cert === null || $signature === null) {
            throw new ValidationException('Certificate or signature missing');
        }

        $algorithmName = strtolower($signature->getSignatureAlgorithm());
        if ($algorithmName !== 'rsassa-pss') {
            throw new ValidationException(
                sprintf('Expected rsassa-pss signature algorithm for ACSP_V2, got: %s', $algorithmName),
            );
        }

        $serverRandom = $signature->getServerRandom();
        $userChallenge = $signature->getUserChallenge();
        $flowType = $signature->getFlowType();
        $interactionTypeUsed = $sessionStatus->getInteractionTypeUsed();

        if ($serverRandom === null || $serverRandom === '') {
            throw new ValidationException('serverRandom is required for ACSP_V2 signature verification');
        }
        if ($userChallenge === null || $userChallenge === '') {
            throw new ValidationException('userChallenge is required for ACSP_V2 signature verification');
        }
        if ($flowType === null || $flowType === '') {
            throw new ValidationException('flowType is required for ACSP_V2 signature verification');
        }
        if ($interactionTypeUsed === null || $interactionTypeUsed === '') {
            throw new ValidationException('interactionTypeUsed is required for ACSP_V2 signature verification');
        }

        if (strlen($serverRandom) < self::SERVER_RANDOM_MIN_LENGTH) {
            throw new ValidationException(
                sprintf('serverRandom must be at least %d characters long', self::SERVER_RANDOM_MIN_LENGTH),
            );
        }
        if (preg_match('/^[a-zA-Z0-9+\/]+={0,2}$/D', $serverRandom) !== 1) {
            throw new ValidationException('serverRandom is not Base64-encoded');
        }
        if (preg_match('/^[a-zA-Z0-9_-]{43}$/D', $userChallenge) !== 1) {
            throw new ValidationException('userChallenge is not a Base64URL-encoded SHA-256 digest');
        }
        if (FlowType::fromString($flowType) === null) {
            throw new ValidationException(sprintf('Unsupported flowType: %s', $flowType));
        }

        // Construct ACSP_V2 payload per documentation:
        // 'smart-id'|'ACSP_V2'|serverRandom|rpChallenge|userChallenge|BASE64(rpName)|BASE64(brokeredRpName)|BASE64(SHA-256(interactions))|interactionTypeUsed|initialCallbackUrl|flowType
        $interactionsHash = hash('sha256', $interactionsBase64, true);
        $interactionsHashBase64 = base64_encode($interactionsHash);

        $acspV2Payload = implode('|', [
            $schemeName->value,
            'ACSP_V2',
            $serverRandom,
            $rpChallenge,
            $userChallenge,
            base64_encode($relyingPartyName),
            base64_encode($brokeredRpName ?? ''),
            $interactionsHashBase64,
            $interactionTypeUsed,
            $initialCallbackUrl ?? '',
            $flowType,
        ]);

        $this->verifyRsaPssSignature($acspV2Payload, $signature, $cert);
    }

    /**
     * @throws ValidationException
     */
    private function verifyRsaPssSignature(
        string $acspV2Payload,
        SessionSignature $sessionSignature,
        SessionCertificate $cert,
    ): void {
        $parsed = $sessionSignature->getParsedAlgorithmParameters();
        if ($parsed === null) {
            throw new ValidationException('signatureAlgorithmParameters is missing from signature');
        }

        $resolved = $parsed->getResolvedHashAlgorithm();
        if ($resolved === null) {
            throw new ValidationException(
                "Unsupported hash algorithm for RSA-PSS: {$parsed->getHashAlgorithm()}",
            );
        }
        $hashAlgo = $resolved->getDigestAlgorithm();

        $saltLength = $parsed->getSaltLength();
        if ($saltLength === null) {
            throw new ValidationException('signatureAlgorithmParameters.saltLength is missing');
        }
        if ($saltLength !== $resolved->getHashLength()) {
            throw new ValidationException(
                sprintf(
                    'signatureAlgorithmParameters.saltLength %d does not match hash octet length %d for %s',
                    $saltLength,
                    $resolved->getHashLength(),
                    $resolved->value,
                ),
            );
        }

        if ($parsed->getMaskGenAlgorithm() === null) {
            throw new ValidationException('signatureAlgorithmParameters.maskGenAlgorithm is missing');
        }

        if ($parsed->getMaskGenAlgorithm() !== 'id-mgf1') {
            throw new ValidationException(
                sprintf('Unsupported maskGenAlgorithm: %s', $parsed->getMaskGenAlgorithm()),
            );
        }

        if ($parsed->getMaskGenHashAlgorithm() === null) {
            throw new ValidationException(
                'signatureAlgorithmParameters.maskGenAlgorithm.parameters.hashAlgorithm is missing',
            );
        }

        $mgfHash = \Sk\SmartId\Enum\HashAlgorithm::fromString($parsed->getMaskGenHashAlgorithm());
        if ($mgfHash === null) {
            throw new ValidationException(
                sprintf('Unsupported maskGenAlgorithm hash: %s', $parsed->getMaskGenHashAlgorithm()),
            );
        }
        if ($mgfHash !== $resolved) {
            throw new ValidationException(
                'maskGenAlgorithm hashAlgorithm does not match signatureAlgorithmParameters hashAlgorithm',
            );
        }

        if ($parsed->getTrailerField() === null) {
            throw new ValidationException('signatureAlgorithmParameters.trailerField is missing');
        }

        if (
            strcasecmp($parsed->getTrailerField(), 'BC') !== 0
            && strcasecmp($parsed->getTrailerField(), '0xBC') !== 0
        ) {
            throw new ValidationException(
                sprintf('Unsupported trailerField: %s', $parsed->getTrailerField()),
            );
        }

        $signatureValue = $sessionSignature->getDecodedValue();

        $certPem = $cert->getPemEncodedCertificate();
        $publicKey = openssl_pkey_get_public($certPem);

        if ($publicKey === false) {
            throw new ValidationException('Failed to extract public key from certificate');
        }

        $keyDetails = openssl_pkey_get_details($publicKey);
        if ($keyDetails === false || !isset($keyDetails['key'])) {
            throw new ValidationException('Failed to extract public key details');
        }

        try {
            /** @var string $keyPem */
            $keyPem = $keyDetails['key'];
            $loadedKey = PublicKeyLoader::load($keyPem);

            if (!$loadedKey instanceof RSAPublicKey) {
                throw new ValidationException('Expected RSA public key for RSA-PSS verification');
            }

            // @phpstan-ignore-next-line (phpseclib fluent interface returns self but typed as mixed)
            $rsaKey = $loadedKey
                ->withHash($hashAlgo)
                ->withMGFHash($hashAlgo)
                ->withPadding(RSA::SIGNATURE_PSS)
                ->withSaltLength($saltLength);

            // Verify signature against UTF-8 bytes of ACSP_V2 payload
            // phpseclib handles hashing internally as part of RSA-PSS
            // @phpstan-ignore method.nonObject (phpseclib fluent interface)
            if (!$rsaKey->verify($acspV2Payload, $signatureValue)) {
                throw new ValidationException('RSA-PSS signature verification failed');
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new ValidationException('RSA-PSS signature verification error: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $certInfo
     * @throws ValidationException
     */
    private function extractIdentity(array $certInfo, string $certPem): AuthenticationIdentity
    {
        if (!isset($certInfo['subject'])) {
            throw new ValidationException('Failed to parse certificate subject');
        }

        /** @var array<string, string|array<int, string>> $subject */
        $subject = $certInfo['subject'];

        $givenName = $this->getSubjectField($subject, ['GN', 'givenName']);
        $surname = $this->getSubjectField($subject, ['SN', 'surname']);
        $serialNumber = $this->getSubjectField($subject, ['serialNumber']);

        $country = '';
        $identityCode = '';

        if ($serialNumber !== '') {
            if (preg_match('/^PNO([A-Z]{2})-(.+)$/', $serialNumber, $matches)) {
                $country = $matches[1];
                $identityCode = $matches[2];
            } elseif (preg_match('/^([A-Z]{2})(.+)$/', $serialNumber, $matches)) {
                $country = $matches[1];
                $identityCode = $matches[2];
            } else {
                $identityCode = $serialNumber;
            }
        }

        if ($country === '') {
            $country = $this->getSubjectField($subject, ['C']);
        }

        $dateOfBirth = $this->extractDateOfBirthFromCert($certInfo, $certPem);

        return new AuthenticationIdentity(
            givenName: $givenName,
            surname: $surname,
            identityCode: $identityCode,
            country: $country,
            dateOfBirthFromCert: $dateOfBirth,
        );
    }

    /**
     * Get a field from the certificate subject, checking multiple possible keys.
     *
     * @param array<string, string|array<int, string>> $subject
     * @param string[] $keys
     */
    private function getSubjectField(array $subject, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($subject[$key])) {
                $value = $subject[$key];
                if (is_array($value)) {
                    return (string) ($value[0] ?? '');
                }

                return (string) $value;
            }
        }

        return '';
    }

    /**
     * Extract date-of-birth from the certificate's Subject Directory Attributes
     * extension (OID 2.5.29.9), looking for the id-pda-dateOfBirth attribute
     * (OID 1.3.6.1.5.5.7.9.1).
     *
     * @param array<string, mixed> $certInfo
     */
    private function extractDateOfBirthFromCert(array $certInfo, string $certPem): ?\DateTimeImmutable
    {
        $dateOfBirthOid = self::DOB_ATTRIBUTE_OID;

        try {
            // Use phpseclib X509 parser — portable across all OpenSSL versions
            $x509 = new \phpseclib3\File\X509();
            $parsed = $x509->loadX509($certPem);

            foreach ($parsed['tbsCertificate']['extensions'] ?? [] as $ext) {
                if ($ext['extnId'] !== 'id-ce-subjectDirectoryAttributes' && $ext['extnId'] !== '2.5.29.9') {
                    continue;
                }

                foreach ($ext['extnValue'] as $attr) {
                    if (($attr['type'] ?? null) !== $dateOfBirthOid) {
                        continue;
                    }

                    foreach ($attr['value'] ?? [] as $val) {
                        $timeStr = $val['generalTime'] ?? $val['utcTime'] ?? null;
                        if (is_string($timeStr)) {
                            $dt = new \DateTimeImmutable($timeStr);

                            return $dt->setTime(0, 0);
                        }
                    }
                }
            }
        } catch (\Exception) {
            // Fall through to openssl_x509_parse approach
        }

        // Fallback: try openssl_x509_parse extension data
        $extensionValue = $certInfo['extensions']['subjectDirectoryAttributes']
            ?? $certInfo['extensions']['2.5.29.9']
            ?? null;

        if ($extensionValue === null || !is_string($extensionValue)) {
            return null;
        }

        try {
            if (preg_match('/(?:dateOfBirth|1\.3\.6\.1\.5\.5\.7\.9\.1)\s*[:=]\s*(\d{8,14}Z?)/s', $extensionValue, $matches)) {
                return $this->parseGeneralizedTimeDate($matches[1]);
            }
        } catch (\Exception) {
            // ignore
        }

        return null;
    }

    private function parseGeneralizedTimeDate(string $time): ?\DateTimeImmutable
    {
        // GeneralizedTime: YYYYMMDDHHmmssZ or YYYYMMDD
        $cleaned = rtrim($time, 'Z');

        // Try YYYYMMDD first (8 digits), then YYYYMMDDHHmmss (14 digits)
        if (strlen($cleaned) >= 8) {
            $dateStr = substr($cleaned, 0, 4) . '-' . substr($cleaned, 4, 2) . '-' . substr($cleaned, 6, 2);
            $date = \DateTimeImmutable::createFromFormat('Y-m-d', $dateStr);
            if ($date !== false && $date->format('Y-m-d') === $dateStr) {
                return $date->setTime(0, 0, 0);
            }
        }

        return null;
    }
}
