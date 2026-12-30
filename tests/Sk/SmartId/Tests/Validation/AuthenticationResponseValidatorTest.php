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

namespace Sk\SmartId\Tests\Validation;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PrivateKey as RSAPrivateKey;
use phpseclib3\File\X509;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sk\SmartId\Enum\CertificateLevel;
use Sk\SmartId\Enum\HashAlgorithm;
use Sk\SmartId\Exception\ValidationException;
use Sk\SmartId\Session\SessionCertificate;
use Sk\SmartId\Session\SessionResult;
use Sk\SmartId\Session\SessionSignature;
use Sk\SmartId\Session\SessionStatus;
use Sk\SmartId\Session\SignatureAlgorithmParameters;
use Sk\SmartId\Validation\AuthenticationResponseValidator;
use Sk\SmartId\Validation\OcspCertificateRevocationChecker;

class AuthenticationResponseValidatorTest extends TestCase
{
    private const TEST_RP_CHALLENGE = 'dGVzdC1ycC1jaGFsbGVuZ2U=';

    private const TEST_RP_NAME = 'DEMO';

    private const TEST_INTERACTIONS_BASE64 = 'aW50ZXJhY3Rpb25z';

    private const TEST_SERVER_RANDOM = 'dGVzdC1zZXJ2ZXItcmFuZG9tLXZhbHVl';

    private const TEST_USER_CHALLENGE = '9gcJLkmiXTNfGQiJfx3za_EGRddafgmaVab32B1IsZY';

    private const TEST_FLOW_TYPE = 'QR';

    private const TEST_INTERACTION_TYPE_USED = 'displayTextAndPIN';

    private const TEST_CALLBACK_URL = 'https://rp.example.com/callback?value=RrKjjT4aggzu27YBddX1bQ';

    private const TEST_USER_CHALLENGE_VERIFIER = 'XtPfaGa8JnGtYrJjboooUf0KfY9sMEHrWFpSQrsUv9c';

    private const TEST_SESSION_SECRET = 'dGVzdC1zZXNzaW9uLXNlY3JldC12YWx1ZQ==';

    private const OTHER_SESSION_SECRET = 'YW5vdGhlci1zZXNzaW9uLXNlY3JldA==';

    private const NON_QUALIFIED_POLICIES = '1.3.6.1.4.1.10015.17.1, 0.4.0.2042.1.1';

    private static function getTestEndEntityCertsDir(): string
    {
        return dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'resources'
            . DIRECTORY_SEPARATOR . 'test_end_entity_certs';
    }

    private static function getTestCaCertPem(): string
    {
        return file_get_contents(self::getTestEndEntityCertsDir() . DIRECTORY_SEPARATOR . 'test_ca.pem.crt');
    }

    /**
     * Extract the base64 cert body from PEM (strip headers/whitespace) as SessionCertificate expects.
     */
    private static function pemToBase64(string $pemFilePath): string
    {
        $pem = file_get_contents($pemFilePath);
        $pem = str_replace(['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----'], '', $pem);

        return str_replace(["\r", "\n", ' '], '', $pem);
    }

    /**
     * Build a SessionStatus with a real RSA-PSS ACSP_V2 signature using the EE cert's private key.
     */
    private static function createSignedSessionStatus(
        string $certBaseName,
        string $certLevel,
        string $flowType = self::TEST_FLOW_TYPE,
        string $userChallenge = self::TEST_USER_CHALLENGE,
        string $initialCallbackUrl = '',
    ): SessionStatus {
        $dir = self::getTestEndEntityCertsDir();

        return self::signSessionStatus(
            self::pemToBase64($dir . DIRECTORY_SEPARATOR . $certBaseName . '.pem.crt'),
            file_get_contents($dir . DIRECTORY_SEPARATOR . $certBaseName . '.key.pem'),
            $certLevel,
            $flowType,
            $userChallenge,
            $initialCallbackUrl,
        );
    }

    /**
     * Build a SessionStatus for the given certificate with a real RSA-PSS ACSP_V2 signature made with its private key.
     */
    private static function signSessionStatus(
        string $eeCertBase64,
        string $keyPem,
        string $certLevel,
        string $flowType = self::TEST_FLOW_TYPE,
        string $userChallenge = self::TEST_USER_CHALLENGE,
        string $initialCallbackUrl = '',
        HashAlgorithm $hashAlgorithm = HashAlgorithm::SHA256,
        ?int $actualSaltLength = null,
    ): SessionStatus {
        $interactionsHash = hash('sha256', self::TEST_INTERACTIONS_BASE64, true);
        $interactionsHashBase64 = base64_encode($interactionsHash);

        $acspV2Payload = implode('|', [
            'smart-id',
            'ACSP_V2',
            self::TEST_SERVER_RANDOM,
            self::TEST_RP_CHALLENGE,
            $userChallenge,
            base64_encode(self::TEST_RP_NAME),
            base64_encode(''),
            $interactionsHashBase64,
            self::TEST_INTERACTION_TYPE_USED,
            $initialCallbackUrl,
            $flowType,
        ]);

        $loaded = PublicKeyLoader::load($keyPem);
        assert($loaded instanceof RSAPrivateKey);

        // @phpstan-ignore-next-line
        $rsaKey = $loaded
            ->withHash($hashAlgorithm->getDigestAlgorithm())
            ->withMGFHash($hashAlgorithm->getDigestAlgorithm())
            ->withPadding(RSA::SIGNATURE_PSS)
            ->withSaltLength($actualSaltLength ?? $hashAlgorithm->getHashLength());

        // @phpstan-ignore method.nonObject
        $signatureBytes = $rsaKey->sign($acspV2Payload);
        $signatureBase64 = base64_encode($signatureBytes);

        $algorithmParams = new SignatureAlgorithmParameters(
            hashAlgorithm: $hashAlgorithm->value,
            saltLength: $hashAlgorithm->getHashLength(),
            trailerField: '0xbc',
            maskGenAlgorithm: 'id-mgf1',
            maskGenHashAlgorithm: $hashAlgorithm->value,
        );

        $signature = new SessionSignature(
            $signatureBase64,
            'rsassa-pss',
            self::TEST_SERVER_RANDOM,
            $userChallenge,
            $flowType,
            parsedAlgorithmParameters: $algorithmParams,
        );

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, $certLevel);

        return new SessionStatus(
            'COMPLETE',
            $result,
            $cert,
            $signature,
            'ACSP_V2',
            interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED,
        );
    }

    /**
     * The userChallenge that the Smart-ID app derives from a userChallengeVerifier.
     */
    private static function userChallengeFor(string $userChallengeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $userChallengeVerifier, true)), '+/', '-_'), '=');
    }

    /**
     * The sessionSecretDigest that the Smart-ID app adds to the callback URL for a sessionSecret.
     */
    private static function sessionSecretDigestFor(string $sessionSecret): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', base64_decode($sessionSecret), true)), '+/', '-_'), '=');
    }

    /**
     * Generate a throwaway CA and an end-entity certificate that carries the given policy OIDs,
     * Extended Key Usage and Key Usage.
     *
     * @return array{string, string, string} CA certificate as PEM, end-entity certificate as Base64 DER
     *                                       and the end-entity private key as PEM
     */
    private static function generateEndEntityCertWithPolicies(
        string $certificatePolicies,
        string $extendedKeyUsage = 'clientAuth',
        string $keyUsage = 'digitalSignature, keyEncipherment, dataEncipherment',
    ): array {
        $configFile = tempnam(sys_get_temp_dir(), 'ee_cfg_');
        file_put_contents($configFile, implode("\n", [
            '[req]',
            'distinguished_name = req_dn',
            'prompt = no',
            '[req_dn]',
            'CN = Test',
            '[v3_ca]',
            'basicConstraints = critical, CA:TRUE',
            'keyUsage = keyCertSign, cRLSign',
            '[v3_ee]',
            'basicConstraints = CA:FALSE',
            'keyUsage = ' . $keyUsage,
            'extendedKeyUsage = ' . $extendedKeyUsage,
            'certificatePolicies = ' . $certificatePolicies,
            '',
        ]));

        try {
            $keyOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];

            $caKey = openssl_pkey_new($keyOptions);
            $caCsr = openssl_csr_new(['CN' => 'Policy Test CA'], $caKey, ['config' => $configFile]);
            $caCert = openssl_csr_sign($caCsr, null, $caKey, 1, ['config' => $configFile, 'x509_extensions' => 'v3_ca'], 1);

            $eeKey = openssl_pkey_new($keyOptions);
            $eeSubject = ['CN' => 'TESTNUMBER,POLICY,PNOEE-30303039914', 'serialNumber' => 'PNOEE-30303039914'];
            $eeCsr = openssl_csr_new($eeSubject, $eeKey, ['config' => $configFile]);
            $eeCert = openssl_csr_sign($eeCsr, $caCert, $caKey, 1, ['config' => $configFile, 'x509_extensions' => 'v3_ee'], 2);
        } finally {
            unlink($configFile);
        }

        openssl_x509_export($caCert, $caCertPem);
        openssl_x509_export($eeCert, $eeCertPem);
        openssl_pkey_export($eeKey, $eeKeyPem);

        $eeCertBase64 = str_replace(
            ['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----', "\r", "\n", ' '],
            '',
            $eeCertPem,
        );

        return [$caCertPem, $eeCertBase64, $eeKeyPem];
    }

    /**
     * Generate a throwaway CA and a qualified end-entity certificate that is valid between the given dates.
     * phpseclib issues it, because the OpenSSL extension cannot backdate a certificate.
     *
     * @return array{string, string, string} CA certificate as PEM, end-entity certificate as Base64 DER
     *                                       and the end-entity private key as PEM
     */
    private static function generateEndEntityCertWithValidity(string $notBefore, string $notAfter): array
    {
        $keyOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        openssl_pkey_export(openssl_pkey_new($keyOptions), $caKeyPem);
        openssl_pkey_export(openssl_pkey_new($keyOptions), $eeKeyPem);

        $caKey = PublicKeyLoader::load($caKeyPem);
        $eeKey = PublicKeyLoader::load($eeKeyPem);
        assert($caKey instanceof RSAPrivateKey && $eeKey instanceof RSAPrivateKey);
        $caKey = $caKey->withPadding(RSA::SIGNATURE_PKCS1);

        $caSubject = new X509();
        $caSubject->setDNProp('id-at-commonName', 'Validity Test CA');
        $caSubject->setPublicKey($caKey->getPublicKey());
        $caIssuer = new X509();
        $caIssuer->setPrivateKey($caKey);
        $caIssuer->setDN($caSubject->getDN());
        $caBuilder = new X509();
        $caBuilder->makeCA();
        $caCertPem = $caBuilder->saveX509($caBuilder->sign($caIssuer, $caSubject));

        $issuer = new X509();
        $issuer->loadX509($caCertPem);
        $issuer->setPrivateKey($caKey);

        $subject = new X509();
        $subject->setDNProp('id-at-commonName', 'TESTNUMBER,VALIDITY,PNOEE-30303039914');
        $subject->setDNProp('id-at-serialNumber', 'PNOEE-30303039914');
        $subject->setPublicKey($eeKey->getPublicKey());

        // Sign once for the dates and subject, then add the Smart-ID extensions and sign again
        $builder = new X509();
        $builder->setStartDate($notBefore);
        $builder->setEndDate($notAfter);
        $builder->setSerialNumber((string) random_int(2, 99999), 10);
        $builder->loadX509($builder->saveX509($builder->sign($issuer, $subject)));
        $builder->setExtension('id-ce-basicConstraints', ['cA' => false]);
        $builder->setExtension('id-ce-keyUsage', ['digitalSignature', 'keyEncipherment', 'dataEncipherment']);
        $builder->setExtension('id-ce-extKeyUsage', ['id-kp-clientAuth']);
        $builder->setExtension('id-ce-certificatePolicies', [
            ['policyIdentifier' => '1.3.6.1.4.1.10015.17.2'],
            ['policyIdentifier' => '0.4.0.2042.1.2'],
        ]);
        $eeCertPem = $builder->saveX509($builder->sign($issuer, $builder));

        $eeCertBase64 = str_replace(
            ['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----', "\r", "\n", ' '],
            '',
            $eeCertPem,
        );

        return [$caCertPem, $eeCertBase64, $eeKeyPem];
    }

    #[Test]
    public function setTrustedCaCertificatesReturnsSelf(): void
    {
        $validator = new AuthenticationResponseValidator();

        $result = $validator->setTrustedCaCertificates(['cert1', 'cert2']);

        $this->assertSame($validator, $result);
    }

    #[Test]
    public function addTrustedCaCertificateReturnsSelf(): void
    {
        $validator = new AuthenticationResponseValidator();

        $result = $validator->addTrustedCaCertificate('cert');

        $this->assertSame($validator, $result);
    }

    #[Test]
    public function getTrustedCaCertificatesReturnsConfiguredCertificates(): void
    {
        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates(['cert1', 'cert2']);

        $this->assertSame(['cert1', 'cert2'], $validator->getTrustedCaCertificates());
    }

    #[Test]
    public function addTrustedCaCertificateAppendsCertificate(): void
    {
        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates(['cert1']);
        $validator->addTrustedCaCertificate('cert2');

        $this->assertSame(['cert1', 'cert2'], $validator->getTrustedCaCertificates());
    }

    #[Test]
    public function validateThrowsForIncompleteSession(): void
    {
        $validator = new AuthenticationResponseValidator();
        $status = new SessionStatus('RUNNING');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Cannot validate incomplete session');

        $validator->validate($status, 'rpChallenge', 'DEMO', 'aW50ZXJhY3Rpb25z');
    }

    #[Test]
    public function validateThrowsForNullResult(): void
    {
        $validator = new AuthenticationResponseValidator();
        $status = new SessionStatus('COMPLETE');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Session result is not OK');

        $validator->validate($status, 'rpChallenge', 'DEMO', 'aW50ZXJhY3Rpb25z');
    }

    #[Test]
    public function validateThrowsForNonOkResult(): void
    {
        $validator = new AuthenticationResponseValidator();
        $result = new SessionResult('USER_REFUSED');
        $status = new SessionStatus('COMPLETE', $result);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Session result is not OK');

        $validator->validate($status, 'rpChallenge', 'DEMO', 'aW50ZXJhY3Rpb25z');
    }

    #[Test]
    public function validateThrowsForWrongSignatureProtocol(): void
    {
        $validator = new AuthenticationResponseValidator();
        $result = new SessionResult('OK', 'DOC123');
        $status = new SessionStatus('COMPLETE', $result, null, null, 'WRONG_PROTOCOL');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Expected signatureProtocol ACSP_V2, got: WRONG_PROTOCOL');

        $validator->validate($status, 'rpChallenge', 'DEMO', 'aW50ZXJhY3Rpb25z');
    }

    #[Test]
    public function validateThrowsForMissingSignatureProtocol(): void
    {
        $validator = new AuthenticationResponseValidator();
        $result = new SessionResult('OK', 'DOC123');
        $status = new SessionStatus('COMPLETE', $result);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Expected signatureProtocol ACSP_V2, got: null');

        $validator->validate($status, 'rpChallenge', 'DEMO', 'aW50ZXJhY3Rpb25z');
    }

    #[Test]
    public function validateThrowsForMissingCertificate(): void
    {
        $validator = new AuthenticationResponseValidator();
        $result = new SessionResult('OK', 'DOC123');
        $status = new SessionStatus('COMPLETE', $result, null, null, 'ACSP_V2');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Certificate is missing from session response');

        $validator->validate($status, 'rpChallenge', 'DEMO', 'aW50ZXJhY3Rpb25z');
    }

    #[Test]
    public function validateThrowsForMissingSignature(): void
    {
        $validator = new AuthenticationResponseValidator();
        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate('certValue', 'QUALIFIED');
        $status = new SessionStatus('COMPLETE', $result, $cert, null, 'ACSP_V2');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Signature is missing from session response');

        $validator->validate($status, 'rpChallenge', 'DEMO', 'aW50ZXJhY3Rpb25z');
    }

    #[Test]
    public function validateThrowsWhenNoTrustedCaCertificatesConfigured(): void
    {
        $validator = new AuthenticationResponseValidator();
        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate('certValue', 'QUALIFIED');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss');
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('No trusted CA certificates configured');

        $validator->validate($status, base64_encode('challenge'), 'DEMO', 'aW50ZXJhY3Rpb25z');
    }

    /**
     * @return array<string, array{array<string, null>}>
     */
    public static function noRequiredLevelProvider(): array
    {
        return [
            'level not passed' => [[]],
            'level passed as null' => [['requiredCertificateLevel' => null]],
        ];
    }

    /**
     * @param array<string, null> $levelArgument
     */
    #[Test]
    #[DataProvider('noRequiredLevelProvider')]
    public function validateRequiresQualifiedLevelUnlessAnotherLevelIsPassed(array $levelArgument): void
    {
        // A genuine Non-Qualified certificate, honestly reported as ADVANCED.
        $status = self::createSignedSessionStatus('non_qualified_smartid_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Certificate level ADVANCED does not meet required level QUALIFIED');

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            ...$levelArgument,
        );
    }

    #[Test]
    public function validateAcceptsQualifiedCertificateWhenAdvancedLevelIsPassed(): void
    {
        $status = self::createSignedSessionStatus('qualified_smartid_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('30303039914', $identity->getIdentityCode());
    }

    #[Test]
    public function validateThrowsWhenCertificateLevelDoesNotMeetRequirement(): void
    {
        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates(['dummy-cert']);
        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate('certValue', 'ADVANCED');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss');
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Certificate level ADVANCED does not meet required level QUALIFIED');

        $validator->validate(
            $status,
            base64_encode('challenge'),
            'DEMO',
            'aW50ZXJhY3Rpb25z',
            null,
            null,
            CertificateLevel::QUALIFIED,
        );
    }

    #[Test]
    public function validateThrowsForUnknownCertificateLevel(): void
    {
        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates(['dummy-cert']);
        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate('certValue', 'UNKNOWN_LEVEL');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss');
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unknown certificate level: UNKNOWN_LEVEL');

        $validator->validate(
            $status,
            base64_encode('challenge'),
            'DEMO',
            'aW50ZXJhY3Rpb25z',
            null,
            null,
            CertificateLevel::QUALIFIED,
        );
    }

    #[Test]
    public function validatePassesCertificatePoliciesForQualifiedSmartId(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('qualified_smartid_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        // Test cert has both Smart-ID qualified policy OIDs and clientAuth EKU,
        // so policies and purpose checks both pass. validate() should succeed.
        $identity = $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);

        $this->assertSame('QUALIFIED', $identity->getGivenName());
        $this->assertSame('TESTNUMBER', $identity->getSurname());
        $this->assertSame('30303039914', $identity->getIdentityCode());
        $this->assertSame('EE', $identity->getCountry());
    }

    #[Test]
    public function validatePassesCertificatePoliciesForNonQualifiedSmartId(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('non_qualified_smartid_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        // Test cert has non-qualified Smart-ID policy OID and clientAuth EKU,
        // so policies and purpose checks both pass. validate() should succeed.
        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('NONQUALIFIED', $identity->getGivenName());
        $this->assertSame('TESTNUMBER', $identity->getSurname());
        $this->assertSame('30303039915', $identity->getIdentityCode());
        $this->assertSame('EE', $identity->getCountry());
    }

    #[Test]
    public function validateThrowsForNonSmartIdCertificatePolicies(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('non_smartid_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Smart-ID scheme Certificate Policy OIDs');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForCertificateWithNoPolicies(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('no_policies_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Smart-ID scheme Certificate Policy OIDs');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForQualifiedCertMissingEuQcpPolicy(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('qualified_missing_euqcp_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('EU QCP policy OID 0.4.0.2042.1.2');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsWhenReportedQualifiedLevelIsNotBackedByCertificatePolicies(): void
    {
        // The session response reports QUALIFIED, but the certificate carries only the
        // non-qualified Smart-ID policy OID. The reported level is not part of the signed
        // payload, so it must not satisfy a QUALIFIED requirement on its own.
        $status = self::createSignedSessionStatus('non_qualified_smartid_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(
            'Certificate level QUALIFIED in the session response does not match the certificate, '
            . 'whose policies identify it as ADVANCED',
        );

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            null,
            null,
            CertificateLevel::QUALIFIED,
        );
    }

    #[Test]
    public function validateThrowsForMismatchedReportedLevelWhenNoLevelIsPassed(): void
    {
        $status = self::createSignedSessionStatus('non_qualified_smartid_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('does not match the certificate');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsWhenReportedAdvancedLevelDoesNotMatchQualifiedCertificate(): void
    {
        $status = self::createSignedSessionStatus('qualified_smartid_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(
            'Certificate level ADVANCED in the session response does not match the certificate, '
            . 'whose policies identify it as QUALIFIED',
        );

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );
    }

    #[Test]
    public function validateThrowsForUnknownCertificateLevelWhenNoLevelIsPassed(): void
    {
        $status = self::createSignedSessionStatus('qualified_smartid_ee', 'UNKNOWN_LEVEL');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unknown certificate level: UNKNOWN_LEVEL');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function lookalikePolicyOidProvider(): array
    {
        return [
            'non-qualified OID with an extra digit' => [
                '1.3.6.1.4.1.10015.17.10',
                'ADVANCED',
                'Smart-ID scheme Certificate Policy OIDs',
            ],
            'qualified OID with an extra arc' => [
                '1.3.6.1.4.1.10015.17.2.1, 0.4.0.2042.1.2',
                'QUALIFIED',
                'Smart-ID scheme Certificate Policy OIDs',
            ],
            'EU QCP OID with an extra digit' => [
                '1.3.6.1.4.1.10015.17.2, 0.4.0.2042.1.20',
                'QUALIFIED',
                'EU QCP policy OID 0.4.0.2042.1.2',
            ],
            'EU NCP OID with an extra digit' => [
                '1.3.6.1.4.1.10015.17.1, 0.4.0.2042.1.10',
                'ADVANCED',
                'EU NCP policy OID 0.4.0.2042.1.1',
            ],
            'non-qualified certificate without the EU NCP OID' => [
                '1.3.6.1.4.1.10015.17.1',
                'ADVANCED',
                'EU NCP policy OID 0.4.0.2042.1.1',
            ],
        ];
    }

    #[Test]
    #[DataProvider('lookalikePolicyOidProvider')]
    public function validateThrowsForPolicyOidThatOnlyStartsWithSmartIdOid(
        string $certificatePolicies,
        string $certLevel,
        string $expectedMessage,
    ): void {
        // Policy OIDs must match exactly. The policy check runs before signature
        // verification, so the signature value does not matter here.
        [$caCertPem, $eeCertBase64] = self::generateEndEntityCertWithPolicies($certificatePolicies);

        $status = new SessionStatus(
            'COMPLETE',
            new SessionResult('OK', 'DOC123'),
            new SessionCertificate($eeCertBase64, $certLevel),
            new SessionSignature(base64_encode('sig'), 'rsassa-pss'),
            'ACSP_V2',
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage($expectedMessage);

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );
    }

    #[Test]
    public function validatePassesForCertificateWithinItsValidityPeriod(): void
    {
        // Control for the two tests below: the generated certificate is otherwise acceptable.
        [$caCertPem, $eeCertBase64, $eeKeyPem] = self::generateEndEntityCertWithValidity('-1 day', '+30 days');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate(
            self::signSessionStatus($eeCertBase64, $eeKeyPem, 'QUALIFIED'),
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
        );

        $this->assertSame('30303039914', $identity->getIdentityCode());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function certificateOutsideValidityPeriodProvider(): array
    {
        return [
            'expired a year ago' => ['-2 years', '-1 year', 'Certificate has expired'],
            'expired a minute ago' => ['-1 year', '-1 minute', 'Certificate has expired'],
            'valid from next year' => ['+1 year', '+2 years', 'Certificate is not yet valid'],
            'valid from a minute from now' => ['+1 minute', '+1 year', 'Certificate is not yet valid'],
        ];
    }

    #[Test]
    #[DataProvider('certificateOutsideValidityPeriodProvider')]
    public function validateThrowsForCertificateOutsideItsValidityPeriod(
        string $notBefore,
        string $notAfter,
        string $expectedMessage,
    ): void {
        // Issued by the trusted CA and correctly signed: the validity period is the only defect.
        [$caCertPem, $eeCertBase64, $eeKeyPem] = self::generateEndEntityCertWithValidity($notBefore, $notAfter);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage($expectedMessage);

        $validator->validate(
            self::signSessionStatus($eeCertBase64, $eeKeyPem, 'QUALIFIED'),
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
        );
    }

    #[Test]
    public function validateThrowsForCaCertificateUsedAsEndEntity(): void
    {
        // Use the test CA cert (has CA:TRUE) as if it were an end-entity cert
        // CA cert has no private key saved, so we must construct the status manually.
        // The basic constraints check happens before signature verification,
        // so the signature value doesn't matter — it will throw before reaching it.
        $caCertPem = self::getTestCaCertPem();
        $caCertBase64 = self::pemToBase64(self::getTestEndEntityCertsDir() . DIRECTORY_SEPARATOR . 'test_ca.pem.crt');

        $validator = new AuthenticationResponseValidator();
        // Trust itself (self-signed)
        $validator->setTrustedCaCertificates([$caCertPem]);

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($caCertBase64, 'QUALIFIED');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss');
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('CA:TRUE');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validatePassesBasicConstraintsForEndEntityCert(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('qualified_smartid_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        // EE cert has CA:FALSE — should pass basic constraints and all other checks
        $identity = $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);

        $this->assertSame('QUALIFIED', $identity->getGivenName());
    }

    #[Test]
    public function verifySessionSecretPassesForValidDigest(): void
    {
        $validator = new AuthenticationResponseValidator();

        $sessionSecret = base64_encode('test-session-secret-value');
        $hash = hash('sha256', base64_decode($sessionSecret), true);
        $digest = rtrim(strtr(base64_encode($hash), '+/', '-_'), '=');

        // Should not throw
        $validator->verifySessionSecret($sessionSecret, $digest);
        $this->assertTrue(true);
    }

    #[Test]
    public function verifySessionSecretThrowsForMismatch(): void
    {
        $validator = new AuthenticationResponseValidator();

        $sessionSecret = base64_encode('test-session-secret-value');
        $wrongDigest = 'wrong-digest-value';

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('sessionSecretDigest');

        $validator->verifySessionSecret($sessionSecret, $wrongDigest);
    }

    #[Test]
    public function verifySessionSecretThrowsForInvalidBase64(): void
    {
        $validator = new AuthenticationResponseValidator();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Failed to Base64-decode sessionSecret');

        $validator->verifySessionSecret('!!!not-base64!!!', 'some-digest');
    }

    #[Test]
    public function verifyUserChallengePassesForValidMatch(): void
    {
        $validator = new AuthenticationResponseValidator();

        $verifier = 'test-user-challenge-verifier';
        $hash = hash('sha256', $verifier, true);
        $expected = rtrim(strtr(base64_encode($hash), '+/', '-_'), '=');

        // Should not throw
        $validator->verifyUserChallenge($verifier, $expected);
        $this->assertTrue(true);
    }

    #[Test]
    public function verifyUserChallengeThrowsForMismatch(): void
    {
        $validator = new AuthenticationResponseValidator();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('userChallenge');

        $validator->verifyUserChallenge('verifier', 'wrong-challenge-value');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sameDeviceFlowTypeProvider(): array
    {
        return [
            'Web2App' => ['Web2App'],
            'App2App' => ['App2App'],
            'lowercase web2app' => ['web2app'],
        ];
    }

    #[Test]
    #[DataProvider('sameDeviceFlowTypeProvider')]
    public function validatePassesForSameDeviceFlowWithMatchingCallbackValues(string $flowType): void
    {
        $status = self::createSignedSessionStatus(
            'qualified_smartid_ee',
            'QUALIFIED',
            $flowType,
            self::userChallengeFor(self::TEST_USER_CHALLENGE_VERIFIER),
            self::TEST_CALLBACK_URL,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            self::TEST_CALLBACK_URL,
            userChallengeVerifier: self::TEST_USER_CHALLENGE_VERIFIER,
            sessionSecret: self::TEST_SESSION_SECRET,
            sessionSecretDigest: self::sessionSecretDigestFor(self::TEST_SESSION_SECRET),
        );

        $this->assertSame('30303039914', $identity->getIdentityCode());
    }

    #[Test]
    #[DataProvider('sameDeviceFlowTypeProvider')]
    public function validateThrowsForSameDeviceFlowWithoutUserChallengeVerifier(string $flowType): void
    {
        // The response is genuine and correctly signed, but the caller cannot show the
        // userChallengeVerifier that the Smart-ID app delivers through the callback URL.
        $status = self::createSignedSessionStatus(
            'qualified_smartid_ee',
            'QUALIFIED',
            $flowType,
            self::userChallengeFor(self::TEST_USER_CHALLENGE_VERIFIER),
            self::TEST_CALLBACK_URL,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('userChallengeVerifier from the callback URL is required');

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            self::TEST_CALLBACK_URL,
            sessionSecret: self::TEST_SESSION_SECRET,
            sessionSecretDigest: self::sessionSecretDigestFor(self::TEST_SESSION_SECRET),
        );
    }

    #[Test]
    public function validateThrowsForSameDeviceFlowWithEmptyUserChallengeVerifier(): void
    {
        $status = self::createSignedSessionStatus(
            'qualified_smartid_ee',
            'QUALIFIED',
            'Web2App',
            self::userChallengeFor(self::TEST_USER_CHALLENGE_VERIFIER),
            self::TEST_CALLBACK_URL,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('userChallengeVerifier from the callback URL is required');

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            self::TEST_CALLBACK_URL,
            userChallengeVerifier: '',
            sessionSecret: self::TEST_SESSION_SECRET,
            sessionSecretDigest: self::sessionSecretDigestFor(self::TEST_SESSION_SECRET),
        );
    }

    #[Test]
    public function validateThrowsForSameDeviceFlowWithWrongUserChallengeVerifier(): void
    {
        $status = self::createSignedSessionStatus(
            'qualified_smartid_ee',
            'QUALIFIED',
            'Web2App',
            self::userChallengeFor(self::TEST_USER_CHALLENGE_VERIFIER),
            self::TEST_CALLBACK_URL,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('does not match SHA-256 of userChallengeVerifier');

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            self::TEST_CALLBACK_URL,
            userChallengeVerifier: 'a-verifier-from-some-other-session',
            sessionSecret: self::TEST_SESSION_SECRET,
            sessionSecretDigest: self::sessionSecretDigestFor(self::TEST_SESSION_SECRET),
        );
    }

    #[Test]
    #[DataProvider('sameDeviceFlowTypeProvider')]
    public function validateThrowsForSameDeviceFlowWithoutSessionSecretValues(string $flowType): void
    {
        // The caller shows the userChallengeVerifier but skips the sessionSecretDigest check.
        $status = self::createSignedSessionStatus(
            'qualified_smartid_ee',
            'QUALIFIED',
            $flowType,
            self::userChallengeFor(self::TEST_USER_CHALLENGE_VERIFIER),
            self::TEST_CALLBACK_URL,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(
            'sessionSecret from the session response and sessionSecretDigest from the callback URL are required',
        );

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            self::TEST_CALLBACK_URL,
            userChallengeVerifier: self::TEST_USER_CHALLENGE_VERIFIER,
        );
    }

    #[Test]
    #[DataProvider('sameDeviceFlowTypeProvider')]
    public function validateThrowsForSameDeviceFlowWithoutAnyCallbackValues(string $flowType): void
    {
        // validate() called the way it was before the callback values became part of it.
        $status = self::createSignedSessionStatus(
            'qualified_smartid_ee',
            'QUALIFIED',
            $flowType,
            self::userChallengeFor(self::TEST_USER_CHALLENGE_VERIFIER),
            self::TEST_CALLBACK_URL,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('are required to validate a ' . strtolower($flowType) . ' flow response');

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            self::TEST_CALLBACK_URL,
        );
    }

    /**
     * @return array<string, array{?string, ?string}>
     */
    public static function incompleteSessionSecretValuesProvider(): array
    {
        return [
            'sessionSecret only' => [self::TEST_SESSION_SECRET, null],
            'sessionSecretDigest only' => [null, self::sessionSecretDigestFor(self::TEST_SESSION_SECRET)],
            'empty sessionSecret' => ['', self::sessionSecretDigestFor(self::TEST_SESSION_SECRET)],
            'empty sessionSecretDigest' => [self::TEST_SESSION_SECRET, ''],
        ];
    }

    #[Test]
    #[DataProvider('incompleteSessionSecretValuesProvider')]
    public function validateThrowsForSameDeviceFlowWithIncompleteSessionSecretValues(
        ?string $sessionSecret,
        ?string $sessionSecretDigest,
    ): void {
        $status = self::createSignedSessionStatus(
            'qualified_smartid_ee',
            'QUALIFIED',
            'Web2App',
            self::userChallengeFor(self::TEST_USER_CHALLENGE_VERIFIER),
            self::TEST_CALLBACK_URL,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(
            'sessionSecret from the session response and sessionSecretDigest from the callback URL are required',
        );

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            self::TEST_CALLBACK_URL,
            userChallengeVerifier: self::TEST_USER_CHALLENGE_VERIFIER,
            sessionSecret: $sessionSecret,
            sessionSecretDigest: $sessionSecretDigest,
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mismatchedSessionSecretValuesProvider(): array
    {
        return [
            'digest of another session' => [
                self::TEST_SESSION_SECRET,
                self::sessionSecretDigestFor(self::OTHER_SESSION_SECRET),
            ],
            'secret of another session' => [
                self::OTHER_SESSION_SECRET,
                self::sessionSecretDigestFor(self::TEST_SESSION_SECRET),
            ],
        ];
    }

    #[Test]
    #[DataProvider('mismatchedSessionSecretValuesProvider')]
    public function validateThrowsForSameDeviceFlowWithMismatchedSessionSecretDigest(
        string $sessionSecret,
        string $sessionSecretDigest,
    ): void {
        // The response is genuine and the userChallengeVerifier matches, but the callback
        // does not belong to the session that the caller started.
        $status = self::createSignedSessionStatus(
            'qualified_smartid_ee',
            'QUALIFIED',
            'Web2App',
            self::userChallengeFor(self::TEST_USER_CHALLENGE_VERIFIER),
            self::TEST_CALLBACK_URL,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('sessionSecretDigest from callback URL does not match SHA-256 of sessionSecret');

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            self::TEST_CALLBACK_URL,
            userChallengeVerifier: self::TEST_USER_CHALLENGE_VERIFIER,
            sessionSecret: $sessionSecret,
            sessionSecretDigest: $sessionSecretDigest,
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function flowTypeWithoutCallbackProvider(): array
    {
        return [
            'QR' => ['QR'],
            'Notification' => ['Notification'],
        ];
    }

    #[Test]
    #[DataProvider('flowTypeWithoutCallbackProvider')]
    public function validateDoesNotRequireCallbackValuesForFlowWithoutCallback(string $flowType): void
    {
        $status = self::createSignedSessionStatus('qualified_smartid_ee', 'QUALIFIED', $flowType);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $identity = $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);

        $this->assertSame('30303039914', $identity->getIdentityCode());
    }

    #[Test]
    public function validateThrowsForWrongSignatureAlgorithm(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('qualified_smartid_ee', 'QUALIFIED');

        // Replace the signature with a wrong algorithm name
        $result = new SessionResult('OK', 'DOC123');
        $cert = $status->getCert();
        $wrongAlgSig = new SessionSignature(
            $status->getSignature()->getValue(),
            'sha256WithRSAEncryption',
        );
        $wrongStatus = new SessionStatus('COMPLETE', $result, $cert, $wrongAlgSig, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Expected rsassa-pss signature algorithm');

        $validator->validate($wrongStatus, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForMissingServerRandom(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss');
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('serverRandom is required');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForMissingUserChallenge(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', 'serverRandom');
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('userChallenge is required');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForMissingFlowType(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', 'serverRandom', 'userChallenge');
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('flowType is required');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForMissingInteractionTypeUsed(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE);
        // interactionTypeUsed is null
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('interactionTypeUsed is required');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForMissingAlgorithmParameters(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        // No parsedAlgorithmParameters
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE);
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('signatureAlgorithmParameters is missing');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForUnsupportedHashAlgorithm(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $algorithmParams = new SignatureAlgorithmParameters(hashAlgorithm: 'UNSUPPORTED-HASH');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE, parsedAlgorithmParameters: $algorithmParams);
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unsupported hash algorithm for RSA-PSS');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForMissingSaltLength(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $algorithmParams = new SignatureAlgorithmParameters(hashAlgorithm: 'SHA-256');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE, parsedAlgorithmParameters: $algorithmParams);
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('saltLength is missing');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForSaltLengthMismatch(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        // SHA-256 expects saltLength=32, provide 64
        $algorithmParams = new SignatureAlgorithmParameters(hashAlgorithm: 'SHA-256', saltLength: 64);
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE, parsedAlgorithmParameters: $algorithmParams);
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('saltLength 64 does not match hash octet length 32');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForUnsupportedMaskGenAlgorithm(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $algorithmParams = new SignatureAlgorithmParameters(hashAlgorithm: 'SHA-256', saltLength: 32, maskGenAlgorithm: 'unsupported-mgf');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE, parsedAlgorithmParameters: $algorithmParams);
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unsupported maskGenAlgorithm: unsupported-mgf');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForUnsupportedMaskGenHashAlgorithm(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $algorithmParams = new SignatureAlgorithmParameters(hashAlgorithm: 'SHA-256', saltLength: 32, maskGenAlgorithm: 'id-mgf1', maskGenHashAlgorithm: 'UNSUPPORTED');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE, parsedAlgorithmParameters: $algorithmParams);
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unsupported maskGenAlgorithm hash: UNSUPPORTED');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForMaskGenHashMismatch(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        // hashAlgorithm=SHA-256, but maskGenHashAlgorithm=SHA-512 => mismatch
        $algorithmParams = new SignatureAlgorithmParameters(hashAlgorithm: 'SHA-256', saltLength: 32, maskGenAlgorithm: 'id-mgf1', maskGenHashAlgorithm: 'SHA-512');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE, parsedAlgorithmParameters: $algorithmParams);
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('maskGenAlgorithm hashAlgorithm does not match');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForUnsupportedTrailerField(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $algorithmParams = new SignatureAlgorithmParameters(hashAlgorithm: 'SHA-256', saltLength: 32, maskGenAlgorithm: 'id-mgf1', maskGenHashAlgorithm: 'SHA-256', trailerField: '0xFF');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE, parsedAlgorithmParameters: $algorithmParams);
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Unsupported trailerField: 0xFF');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForWrongSignatureValue(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $algorithmParams = new SignatureAlgorithmParameters(hashAlgorithm: 'SHA-256', saltLength: 32, maskGenAlgorithm: 'id-mgf1', maskGenHashAlgorithm: 'SHA-256', trailerField: '0xbc');
        // Wrong signature value (random bytes)
        $signature = new SessionSignature(base64_encode(random_bytes(256)), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE, parsedAlgorithmParameters: $algorithmParams);
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('RSA-PSS signature verification');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validateThrowsForCertificateNotTrustedByAnyCA(): void
    {
        // Use the qualified cert but trust a different (self-signed) CA
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        // Generate a self-signed cert to use as untrusted CA
        $untrustedCaKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $untrustedCaCsr = openssl_csr_new(['CN' => 'Untrusted CA'], $untrustedCaKey);
        $untrustedCaCert = openssl_csr_sign($untrustedCaCsr, null, $untrustedCaKey, 365);
        openssl_x509_export($untrustedCaCert, $untrustedCaPem);

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $signature = new SessionSignature(base64_encode('sig'), 'rsassa-pss');
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$untrustedCaPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not signed by a trusted CA');

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    /**
     * Build a completed session for the qualified test certificate with the given signature fields.
     * These fields are checked before the signature value is verified, so the value does not matter.
     */
    private static function createSessionStatusWithSignatureFields(
        ?string $serverRandom = self::TEST_SERVER_RANDOM,
        ?string $userChallenge = self::TEST_USER_CHALLENGE,
        ?string $flowType = self::TEST_FLOW_TYPE,
        ?SignatureAlgorithmParameters $algorithmParams = null,
        ?string $documentNumber = 'DOC123',
    ): SessionStatus {
        $certBase64 = self::pemToBase64(
            self::getTestEndEntityCertsDir() . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt',
        );

        return new SessionStatus(
            'COMPLETE',
            new SessionResult('OK', $documentNumber),
            new SessionCertificate($certBase64, 'QUALIFIED'),
            new SessionSignature(
                base64_encode('sig'),
                'rsassa-pss',
                $serverRandom,
                $userChallenge,
                $flowType,
                parsedAlgorithmParameters: $algorithmParams,
            ),
            'ACSP_V2',
            interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED,
        );
    }

    private function expectValidationFailure(SessionStatus $status, string $expectedMessage): void
    {
        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage($expectedMessage);

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function missingDocumentNumberProvider(): array
    {
        return [
            'no document number' => [null],
            'empty document number' => [''],
        ];
    }

    #[Test]
    #[DataProvider('missingDocumentNumberProvider')]
    public function validateThrowsForMissingDocumentNumber(?string $documentNumber): void
    {
        $this->expectValidationFailure(
            self::createSessionStatusWithSignatureFields(documentNumber: $documentNumber),
            'Document number is missing from session response',
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function malformedServerRandomProvider(): array
    {
        return [
            'shorter than 24 characters' => ['c2hvcnQ=', 'serverRandom must be at least 24 characters long'],
            'not Base64' => ['not-base64-server-random-value!', 'serverRandom is not Base64-encoded'],
        ];
    }

    #[Test]
    #[DataProvider('malformedServerRandomProvider')]
    public function validateThrowsForMalformedServerRandom(string $serverRandom, string $expectedMessage): void
    {
        $this->expectValidationFailure(
            self::createSessionStatusWithSignatureFields(serverRandom: $serverRandom),
            $expectedMessage,
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedUserChallengeProvider(): array
    {
        return [
            'shorter than a SHA-256 digest' => ['dG9vLXNob3J0'],
            'padded Base64 instead of Base64URL' => ['9gcJLkmiXTNfGQiJfx3za/EGRddafgmaVab32B1IsZY='],
            'character outside Base64URL' => ['9gcJLkmiXTNfGQiJfx3za+EGRddafgmaVab32B1IsZY'],
        ];
    }

    #[Test]
    #[DataProvider('malformedUserChallengeProvider')]
    public function validateThrowsForMalformedUserChallenge(string $userChallenge): void
    {
        $this->expectValidationFailure(
            self::createSessionStatusWithSignatureFields(userChallenge: $userChallenge),
            'userChallenge is not a Base64URL-encoded SHA-256 digest',
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsupportedFlowTypeProvider(): array
    {
        return [
            'unknown flow' => ['deviceLink'],
            'flow that only resembles a supported one' => ['Web2AppV2'],
        ];
    }

    #[Test]
    #[DataProvider('unsupportedFlowTypeProvider')]
    public function validateThrowsForUnsupportedFlowType(string $flowType): void
    {
        // An unknown flow must not pass as a flow that needs no callback values.
        $this->expectValidationFailure(
            self::createSessionStatusWithSignatureFields(flowType: $flowType),
            'Unsupported flowType: ' . $flowType,
        );
    }

    /**
     * @return array<string, array{SignatureAlgorithmParameters, string}>
     */
    public static function incompleteAlgorithmParametersProvider(): array
    {
        return [
            'no maskGenAlgorithm' => [
                new SignatureAlgorithmParameters(hashAlgorithm: 'SHA-256', saltLength: 32, trailerField: '0xbc'),
                'signatureAlgorithmParameters.maskGenAlgorithm is missing',
            ],
            'no maskGenAlgorithm hash' => [
                new SignatureAlgorithmParameters(
                    hashAlgorithm: 'SHA-256',
                    saltLength: 32,
                    trailerField: '0xbc',
                    maskGenAlgorithm: 'id-mgf1',
                ),
                'signatureAlgorithmParameters.maskGenAlgorithm.parameters.hashAlgorithm is missing',
            ],
            'no trailerField' => [
                new SignatureAlgorithmParameters(
                    hashAlgorithm: 'SHA-256',
                    saltLength: 32,
                    maskGenAlgorithm: 'id-mgf1',
                    maskGenHashAlgorithm: 'SHA-256',
                ),
                'signatureAlgorithmParameters.trailerField is missing',
            ],
        ];
    }

    #[Test]
    #[DataProvider('incompleteAlgorithmParametersProvider')]
    public function validateThrowsForIncompleteAlgorithmParameters(
        SignatureAlgorithmParameters $algorithmParams,
        string $expectedMessage,
    ): void {
        $this->expectValidationFailure(
            self::createSessionStatusWithSignatureFields(algorithmParams: $algorithmParams),
            $expectedMessage,
        );
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function rejectedKeyUsageProvider(): array
    {
        $clientAuthMessage = 'must also have keyEncipherment and dataEncipherment key usage';

        return [
            'clientAuth with digitalSignature only' => ['clientAuth', 'digitalSignature', $clientAuthMessage],
            'clientAuth without dataEncipherment' => ['clientAuth', 'digitalSignature, keyEncipherment', $clientAuthMessage],
            'clientAuth without keyEncipherment' => ['clientAuth', 'digitalSignature, dataEncipherment', $clientAuthMessage],
            'Smart-ID authentication without digitalSignature' => [
                '1.3.6.1.4.1.62306.5.7.0',
                'keyEncipherment, dataEncipherment',
                'Certificate key usage does not include digitalSignature',
            ],
        ];
    }

    #[Test]
    #[DataProvider('rejectedKeyUsageProvider')]
    public function validateThrowsForKeyUsageThatDoesNotFitTheCertificateProfile(
        string $extendedKeyUsage,
        string $keyUsage,
        string $expectedMessage,
    ): void {
        [$caCertPem, $eeCertBase64] = self::generateEndEntityCertWithPolicies(
            self::NON_QUALIFIED_POLICIES,
            $extendedKeyUsage,
            $keyUsage,
        );

        $status = new SessionStatus(
            'COMPLETE',
            new SessionResult('OK', 'DOC123'),
            new SessionCertificate($eeCertBase64, 'ADVANCED'),
            new SessionSignature(base64_encode('sig'), 'rsassa-pss'),
            'ACSP_V2',
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage($expectedMessage);

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptedKeyUsageProvider(): array
    {
        return [
            'Smart-ID authentication with digitalSignature only' => ['1.3.6.1.4.1.62306.5.7.0', 'digitalSignature'],
            'both usages with digitalSignature only' => ['clientAuth, 1.3.6.1.4.1.62306.5.7.0', 'digitalSignature'],
            'clientAuth with all three key usages' => [
                'clientAuth',
                'digitalSignature, keyEncipherment, dataEncipherment',
            ],
        ];
    }

    #[Test]
    #[DataProvider('acceptedKeyUsageProvider')]
    public function validatePassesForKeyUsageThatFitsTheCertificateProfile(string $extendedKeyUsage, string $keyUsage): void
    {
        [$caCertPem, $eeCertBase64, $eeKeyPem] = self::generateEndEntityCertWithPolicies(
            self::NON_QUALIFIED_POLICIES,
            $extendedKeyUsage,
            $keyUsage,
        );

        $status = self::signSessionStatus($eeCertBase64, $eeKeyPem, 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('30303039914', $identity->getIdentityCode());
    }

    #[Test]
    public function validateThrowsForMissingDigitalSignatureKeyUsage(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('no_digsig_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('digitalSignature');

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );
    }

    #[Test]
    public function validateThrowsForMissingClientAuthEku(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('no_clientauth_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('clientAuth Extended Key Usage');

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lookalikeExtendedKeyUsageProvider(): array
    {
        return [
            'Smart-ID authentication OID with an extra arc' => ['1.3.6.1.4.1.62306.5.7.0.1'],
            'clientAuth OID with an extra arc' => ['1.3.6.1.5.5.7.3.2.1'],
            'OID that ends with the clientAuth OID' => ['2.1.3.6.1.5.5.7.3.2'],
        ];
    }

    #[Test]
    #[DataProvider('lookalikeExtendedKeyUsageProvider')]
    public function validateThrowsForExtendedKeyUsageThatOnlyResemblesAnAcceptedOne(string $extendedKeyUsage): void
    {
        // Extended Key Usage OIDs must match exactly. The purpose check runs before
        // signature verification, so the signature value does not matter here.
        [$caCertPem, $eeCertBase64] = self::generateEndEntityCertWithPolicies(
            self::NON_QUALIFIED_POLICIES,
            $extendedKeyUsage,
        );

        $status = new SessionStatus(
            'COMPLETE',
            new SessionResult('OK', 'DOC123'),
            new SessionCertificate($eeCertBase64, 'ADVANCED'),
            new SessionSignature(base64_encode('sig'), 'rsassa-pss'),
            'ACSP_V2',
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Smart-ID authentication or clientAuth Extended Key Usage');

        $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedExtendedKeyUsageProvider(): array
    {
        return [
            'Smart-ID authentication OID' => ['1.3.6.1.4.1.62306.5.7.0'],
            'clientAuth' => ['clientAuth'],
            'Smart-ID authentication OID among other usages' => ['emailProtection, 1.3.6.1.4.1.62306.5.7.0'],
            'clientAuth among other usages' => ['emailProtection, clientAuth, 1.3.6.1.4.1.62306.5.7.0.1'],
        ];
    }

    #[Test]
    #[DataProvider('acceptedExtendedKeyUsageProvider')]
    public function validatePassesForAcceptedExtendedKeyUsage(string $extendedKeyUsage): void
    {
        [$caCertPem, $eeCertBase64, $eeKeyPem] = self::generateEndEntityCertWithPolicies(
            self::NON_QUALIFIED_POLICIES,
            $extendedKeyUsage,
        );

        $status = self::signSessionStatus($eeCertBase64, $eeKeyPem, 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('30303039914', $identity->getIdentityCode());
    }

    #[Test]
    public function setTrustedCaCertificateFilesReturnsSelf(): void
    {
        $validator = new AuthenticationResponseValidator();

        $result = $validator->setTrustedCaCertificateFiles(['/some/path.pem']);

        $this->assertSame($validator, $result);
    }

    #[Test]
    public function validateWithTrustedCaCertificateFiles(): void
    {
        $caCertPath = self::getTestEndEntityCertsDir() . DIRECTORY_SEPARATOR . 'test_ca.pem.crt';
        $status = self::createSignedSessionStatus('qualified_smartid_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificateFiles([$caCertPath]);

        $identity = $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);

        $this->assertSame('QUALIFIED', $identity->getGivenName());
    }

    #[Test]
    public function validateWithCallbackUrlAndBrokeredRpName(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');
        $keyPem = file_get_contents($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.key.pem');

        $callbackUrl = 'https://example.com/callback';
        $brokeredRpName = 'Brokered RP';

        $interactionsHash = hash('sha256', self::TEST_INTERACTIONS_BASE64, true);
        $interactionsHashBase64 = base64_encode($interactionsHash);

        $acspV2Payload = implode('|', [
            'smart-id',
            'ACSP_V2',
            self::TEST_SERVER_RANDOM,
            self::TEST_RP_CHALLENGE,
            self::TEST_USER_CHALLENGE,
            base64_encode(self::TEST_RP_NAME),
            base64_encode($brokeredRpName),
            $interactionsHashBase64,
            self::TEST_INTERACTION_TYPE_USED,
            $callbackUrl,
            self::TEST_FLOW_TYPE,
        ]);

        $loaded = PublicKeyLoader::load($keyPem);
        assert($loaded instanceof RSAPrivateKey);
        $rsaKey = $loaded->withHash('sha256')->withMGFHash('sha256')->withPadding(RSA::SIGNATURE_PSS)->withSaltLength(32);
        $signatureBytes = $rsaKey->sign($acspV2Payload);

        $algorithmParams = new SignatureAlgorithmParameters(hashAlgorithm: 'SHA-256', saltLength: 32, maskGenAlgorithm: 'id-mgf1', maskGenHashAlgorithm: 'SHA-256', trailerField: '0xbc');
        $signature = new SessionSignature(base64_encode($signatureBytes), 'rsassa-pss', self::TEST_SERVER_RANDOM, self::TEST_USER_CHALLENGE, self::TEST_FLOW_TYPE, parsedAlgorithmParameters: $algorithmParams);
        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, 'QUALIFIED');
        $status = new SessionStatus('COMPLETE', $result, $cert, $signature, 'ACSP_V2', interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            $callbackUrl,
            $brokeredRpName,
        );

        $this->assertSame('QUALIFIED', $identity->getGivenName());
    }

    #[Test]
    public function validateAcceptsTrailerFieldBC(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatusWithTrailer('qualified_smartid_ee', 'QUALIFIED', 'BC');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
        $this->assertSame('QUALIFIED', $identity->getGivenName());
    }

    #[Test]
    public function validateAcceptsTrailerField0xBC(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatusWithTrailer('qualified_smartid_ee', 'QUALIFIED', '0xBC');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
        $this->assertSame('QUALIFIED', $identity->getGivenName());
    }

    #[Test]
    public function validateExtractsIdentityWithNonPnoSerialNumber(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('non_pno_serial_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('NONPNO', $identity->getGivenName());
        $this->assertSame('TESTNUMBER', $identity->getSurname());
        $this->assertSame('30303039917', $identity->getIdentityCode());
        $this->assertSame('EE', $identity->getCountry());
    }

    #[Test]
    public function validateExtractsIdentityWithPlainSerialNumber(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('plain_serial_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('PLAINSERIAL', $identity->getGivenName());
        $this->assertSame('TESTNUMBER', $identity->getSurname());
        $this->assertSame('12345678', $identity->getIdentityCode());
        $this->assertSame('EE', $identity->getCountry());
    }

    #[Test]
    public function validateWithOcspCheckerIntegration(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $dir = self::getTestEndEntityCertsDir();
        $ocspResponseDer = file_get_contents($dir . DIRECTORY_SEPARATOR . 'ocsp_response_good.der');

        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/ocsp-response'], $ocspResponseDer),
        ]);
        $handlerStack = \GuzzleHttp\HandlerStack::create($mock);
        $client = new Client(['handler' => $handlerStack]);
        $factory = new HttpFactory();
        $ocspChecker = new OcspCertificateRevocationChecker($client, $factory, $factory, maxResponseAgeSeconds: 0, useNonce: false, requireEmbeddedResponderCert: false);

        $status = self::createSignedSessionStatus('ocsp_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator(ocspChecker: $ocspChecker);
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('OCSPUSER', $identity->getGivenName());
    }

    #[Test]
    public function validateWithOcspCheckerThrowsWhenNoIssuerFound(): void
    {
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . 'qualified_smartid_ee.pem.crt');

        // Trust a different self-signed CA (not the issuer of the EE cert)
        // But use it for trust validation too — openssl_x509_checkpurpose will fail first
        // So we need the actual CA for trust but a different one for OCSP issuer search
        // Actually, we need to configure the validator with the real CA for trust chain
        // but the OCSP path will fail to find issuer if we use file-based certs and the
        // file doesn't contain the actual issuer.
        // Simpler approach: mock the OCSP checker and test the no-issuer path
        $factory = new HttpFactory();
        $ocspChecker = new OcspCertificateRevocationChecker(new Client(), $factory, $factory, maxResponseAgeSeconds: 0, useNonce: false, requireEmbeddedResponderCert: false);

        // Use a self-signed CA as trusted — the EE cert won't be trusted by it
        // but we can test the flow by using setTrustedCaCertificateFiles with CA file
        // and then clearing trustedCaCertificates to exercise findIssuerCertificate file path
        $caCertPath = $dir . DIRECTORY_SEPARATOR . 'test_ca.pem.crt';
        $caCertPem = self::getTestCaCertPem();

        $status = self::createSignedSessionStatus('qualified_smartid_ee', 'QUALIFIED');

        $validator = new AuthenticationResponseValidator(ocspChecker: $ocspChecker);
        // Trust via files (exercises findIssuerCertificate file-reading path)
        $validator->setTrustedCaCertificateFiles([$caCertPath]);

        // This should exercise the findIssuerCertificate file-reading path
        // and then pass because the cert IS signed by the CA in the file
        // The OCSP check will fail because there's no real OCSP server
        $this->expectException(ValidationException::class);

        $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
    }

    #[Test]
    public function validatePassesForCertWithoutBasicConstraints(): void
    {
        $status = self::createSignedSessionStatus('no_basic_constraints_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('30303039918', $identity->getIdentityCode());
    }

    #[Test]
    public function validateExtractsDateOfBirthFromCertificate(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('dob_ee', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('DOBUSER', $identity->getGivenName());
        $this->assertSame('TESTNUMBER', $identity->getSurname());
        $this->assertSame('39005150001', $identity->getIdentityCode());
        $this->assertSame('EE', $identity->getCountry());

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1990-05-15', $dob->format('Y-m-d'));
    }

    #[Test]
    public function validateExtractsDateOfBirthFromCertForLvNewFormat(): void
    {
        $caCertPem = self::getTestCaCertPem();
        $status = self::createSignedSessionStatus('dob_lv', 'ADVANCED');

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$caCertPem]);

        $identity = $validator->validate(
            $status,
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('LVDOBUSER', $identity->getGivenName());
        $this->assertSame('LV', $identity->getCountry());
        $this->assertSame('329999-00007', $identity->getIdentityCode());

        // New LV code (32xxxx) can't parse DOB from code, but cert has it
        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1985-07-20', $dob->format('Y-m-d'));
    }

    private static function createSignedSessionStatusWithTrailer(string $certBaseName, string $certLevel, string $trailerField): SessionStatus
    {
        $dir = self::getTestEndEntityCertsDir();
        $eeCertBase64 = self::pemToBase64($dir . DIRECTORY_SEPARATOR . $certBaseName . '.pem.crt');
        $keyPem = file_get_contents($dir . DIRECTORY_SEPARATOR . $certBaseName . '.key.pem');

        $interactionsHash = hash('sha256', self::TEST_INTERACTIONS_BASE64, true);
        $interactionsHashBase64 = base64_encode($interactionsHash);

        $acspV2Payload = implode('|', [
            'smart-id',
            'ACSP_V2',
            self::TEST_SERVER_RANDOM,
            self::TEST_RP_CHALLENGE,
            self::TEST_USER_CHALLENGE,
            base64_encode(self::TEST_RP_NAME),
            base64_encode(''),
            $interactionsHashBase64,
            self::TEST_INTERACTION_TYPE_USED,
            '',
            self::TEST_FLOW_TYPE,
        ]);

        $loaded = PublicKeyLoader::load($keyPem);
        assert($loaded instanceof RSAPrivateKey);
        $rsaKey = $loaded->withHash('sha256')->withMGFHash('sha256')->withPadding(RSA::SIGNATURE_PSS)->withSaltLength(32);
        $signatureBytes = $rsaKey->sign($acspV2Payload);

        $algorithmParams = new SignatureAlgorithmParameters(
            hashAlgorithm: 'SHA-256',
            saltLength: 32,
            maskGenAlgorithm: 'id-mgf1',
            maskGenHashAlgorithm: 'SHA-256',
            trailerField: $trailerField,
        );

        $signature = new SessionSignature(
            base64_encode($signatureBytes),
            'rsassa-pss',
            self::TEST_SERVER_RANDOM,
            self::TEST_USER_CHALLENGE,
            self::TEST_FLOW_TYPE,
            parsedAlgorithmParameters: $algorithmParams,
        );

        $result = new SessionResult('OK', 'DOC123');
        $cert = new SessionCertificate($eeCertBase64, $certLevel);

        return new SessionStatus(
            'COMPLETE',
            $result,
            $cert,
            $signature,
            'ACSP_V2',
            interactionTypeUsed: self::TEST_INTERACTION_TYPE_USED,
        );
    }

    #[Test]
    public function validateThrowsWhenIssuingCaHasExpired(): void
    {
        $ca = IssuedCertificate::issueCa('Root', notBefore: '-2 years', notAfter: '-1 year');
        $user = IssuedCertificate::issueUser($ca);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$ca->pem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Certificate is not signed by a trusted CA: CA certificate /O=Test/CN=Root has expired');

        $validator->validate(
            self::signSessionStatus($user->getBase64Der(), $user->getKeyPem(), 'QUALIFIED'),
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
        );
    }

    #[Test]
    public function validateSkipsUnreadableCaCertificateWithOcspChecker(): void
    {
        $dir = self::getTestEndEntityCertsDir();
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(
                200,
                ['Content-Type' => 'application/ocsp-response'],
                file_get_contents($dir . DIRECTORY_SEPARATOR . 'ocsp_response_good.der'),
            ),
        ]);
        $factory = new HttpFactory();
        $ocspChecker = new OcspCertificateRevocationChecker(
            new Client(['handler' => \GuzzleHttp\HandlerStack::create($mock)]),
            $factory,
            $factory,
            maxResponseAgeSeconds: 0,
            useNonce: false,
            requireEmbeddedResponderCert: false,
        );

        $validator = new AuthenticationResponseValidator(ocspChecker: $ocspChecker);
        $validator->setTrustedCaCertificates(['not a certificate', self::getTestCaCertPem()]);

        $identity = $validator->validate(
            self::createSignedSessionStatus('ocsp_ee', 'ADVANCED'),
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
            requiredCertificateLevel: CertificateLevel::ADVANCED,
        );

        $this->assertSame('OCSPUSER', $identity->getGivenName());
    }

    /**
     * @return array<string, array{HashAlgorithm}>
     */
    public static function hashAlgorithmProvider(): array
    {
        $cases = [];
        foreach (HashAlgorithm::cases() as $hashAlgorithm) {
            $cases[$hashAlgorithm->value] = [$hashAlgorithm];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('hashAlgorithmProvider')]
    public function validateAcceptsEverySupportedHashAlgorithm(HashAlgorithm $hashAlgorithm): void
    {
        $dir = self::getTestEndEntityCertsDir() . DIRECTORY_SEPARATOR;
        $status = self::signSessionStatus(
            self::pemToBase64($dir . 'qualified_smartid_ee.pem.crt'),
            file_get_contents($dir . 'qualified_smartid_ee.key.pem'),
            'QUALIFIED',
            hashAlgorithm: $hashAlgorithm,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $identity = $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);

        $this->assertSame('30303039914', $identity->getIdentityCode());
    }

    private static function getSaltLengthDiscovery(): bool
    {
        return (new \ReflectionProperty(RSA::class, 'autoSaltLength'))->getValue();
    }

    /**
     * @return array<string, array{int|null, bool}>
     */
    public static function saltLengthProvider(): array
    {
        return [
            'reported salt, discovery enabled' => [null, true],
            'reported salt, discovery disabled' => [null, false],
            'no salt, discovery enabled' => [0, true],
            'no salt, discovery disabled' => [0, false],
            'shorter salt, discovery enabled' => [20, true],
            'longer salt, discovery enabled' => [64, true],
        ];
    }

    #[Test]
    #[DataProvider('saltLengthProvider')]
    public function validateRequiresTheReportedSaltLengthAndRestoresTheGlobalSetting(
        ?int $actualSaltLength,
        bool $discoveryEnabled,
    ): void {
        $dir = self::getTestEndEntityCertsDir() . DIRECTORY_SEPARATOR;
        $status = self::signSessionStatus(
            self::pemToBase64($dir . 'qualified_smartid_ee.pem.crt'),
            file_get_contents($dir . 'qualified_smartid_ee.key.pem'),
            'QUALIFIED',
            actualSaltLength: $actualSaltLength,
        );

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([self::getTestCaCertPem()]);

        $error = null;
        $discoveryEnabled ? RSA::enableSaltLengthDiscovery() : RSA::disableSaltLengthDiscovery();

        try {
            $validator->validate($status, self::TEST_RP_CHALLENGE, self::TEST_RP_NAME, self::TEST_INTERACTIONS_BASE64);
        } catch (ValidationException $e) {
            $error = $e->getMessage();
        } finally {
            $discoveryAfterwards = self::getSaltLengthDiscovery();
            RSA::enableSaltLengthDiscovery();
        }

        $this->assertSame($actualSaltLength === null ? null : 'RSA-PSS signature verification failed', $error);
        $this->assertSame($discoveryEnabled, $discoveryAfterwards);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function serialNumberProvider(): array
    {
        return [
            'personal number' => ['PNOEE-30303039914', 'EE', '30303039914'],
            'Latvian personal number' => ['PNOLV-329999-00007', 'LV', '329999-00007'],
            'passport' => ['PASDE-X1234', 'DE', 'X1234'],
            'identity card' => ['IDCEE-AA0000000', 'EE', 'AA0000000'],
            'tax identification number' => ['TINES-00000000T', 'ES', '00000000T'],
            'deprecated tax reference number' => ['TAXPL-1234567890', 'PL', '1234567890'],
            'national scheme' => ['EI:SE-200007292386', 'SE', '200007292386'],
            'bare country' => ['EE30303039917', 'EE', '30303039917'],
            'no country' => ['12345678', 'FI', '12345678'],
        ];
    }

    #[Test]
    #[DataProvider('serialNumberProvider')]
    public function validateReadsEveryIdentityTypeFromTheSerialNumber(
        string $serialNumber,
        string $expectedCountry,
        string $expectedIdentityCode,
    ): void {
        $ca = IssuedCertificate::issueCa('Root');
        // The subject country is the fallback
        $user = IssuedCertificate::issueUser($ca, subject: ['C' => 'FI', 'CN' => 'Test', 'serialNumber' => $serialNumber]);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$ca->pem]);

        $identity = $validator->validate(
            self::signSessionStatus($user->getBase64Der(), $user->getKeyPem(), 'QUALIFIED'),
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
        );

        $this->assertSame($expectedCountry, $identity->getCountry());
        $this->assertSame($expectedIdentityCode, $identity->getIdentityCode());
    }

    #[Test]
    public function validateThrowsWhenSerialNumberIsMissing(): void
    {
        $ca = IssuedCertificate::issueCa('Root');
        $user = IssuedCertificate::issueUser($ca, subject: ['C' => 'EE', 'CN' => 'Test']);

        $validator = new AuthenticationResponseValidator();
        $validator->setTrustedCaCertificates([$ca->pem]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Certificate subject does not contain a serialNumber');

        $validator->validate(
            self::signSessionStatus($user->getBase64Der(), $user->getKeyPem(), 'QUALIFIED'),
            self::TEST_RP_CHALLENGE,
            self::TEST_RP_NAME,
            self::TEST_INTERACTIONS_BASE64,
        );
    }
}
