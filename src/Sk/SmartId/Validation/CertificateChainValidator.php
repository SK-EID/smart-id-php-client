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

use phpseclib3\File\ASN1;
use phpseclib3\File\ASN1\Element;
use phpseclib3\File\ASN1\Maps\HashAlgorithm;
use phpseclib3\File\ASN1\Maps\RSASSA_PSS_params;
use phpseclib3\File\X509;
use phpseclib3\Math\BigInteger;
use Psr\Log\LoggerInterface;
use Sk\SmartId\Exception\ValidationException;

/**
 * Validates the certificate chain from a user certificate up to a trusted CA certificate.
 *
 * @internal
 *
 * @phpstan-type ParsedCertificate array{
 *     x509: \OpenSSLCertificate,
 *     fingerprint: string,
 *     signatureAlgorithms: list<string>,
 *     keyType: int,
 *     keyBits: int,
 *     curve: string|null,
 *     name: string,
 *     distinguishedName: array<string, mixed>,
 *     subject: string,
 *     issuer: string,
 *     validFrom: int,
 *     validTo: int,
 *     extensions: list<array{oid: string, critical: bool, value: mixed}>
 * }
 */
final class CertificateChainValidator
{
    /** Maximum number of CA certificates in a chain */
    private const MAX_CA_CERTIFICATES = 5;

    private const OID_KEY_USAGE = '2.5.29.15';

    private const OID_SUBJECT_ALT_NAME = '2.5.29.17';

    private const OID_BASIC_CONSTRAINTS = '2.5.29.19';

    private const OID_NAME_CONSTRAINTS = '2.5.29.30';

    private const OID_CERTIFICATE_POLICIES = '2.5.29.32';

    private const OID_EXTENDED_KEY_USAGE = '2.5.29.37';

    /** Extensions that are allowed to be critical */
    private const SUPPORTED_CRITICAL_EXTENSIONS = [
        self::OID_BASIC_CONSTRAINTS,
        self::OID_KEY_USAGE,
        self::OID_EXTENDED_KEY_USAGE,
        self::OID_CERTIFICATE_POLICIES,
        self::OID_SUBJECT_ALT_NAME,
    ];

    private const OID_RSASSA_PSS = '1.2.840.113549.1.1.10';

    /** Allowed signature and hash algorithms */
    private const ALLOWED_SIGNATURE_ALGORITHMS = [
        // RSA
        '1.2.840.113549.1.1.5',
        '1.3.14.3.2.29',
        '1.2.840.113549.1.1.11',
        '1.2.840.113549.1.1.12',
        '1.2.840.113549.1.1.13',
        '1.2.840.113549.1.1.14',
        '1.2.840.113549.1.1.15',
        '1.2.840.113549.1.1.16',
        '2.16.840.1.101.3.4.3.13',
        '2.16.840.1.101.3.4.3.14',
        '2.16.840.1.101.3.4.3.15',
        '2.16.840.1.101.3.4.3.16',
        // ECDSA
        '1.2.840.10045.4.1',
        '1.2.840.10045.4.3.1',
        '1.2.840.10045.4.3.2',
        '1.2.840.10045.4.3.3',
        '1.2.840.10045.4.3.4',
        '2.16.840.1.101.3.4.3.9',
        '2.16.840.1.101.3.4.3.10',
        '2.16.840.1.101.3.4.3.11',
        '2.16.840.1.101.3.4.3.12',
        // EdDSA
        '1.3.101.112',
        '1.3.101.113',
        // DSA
        '1.2.840.10040.4.3',
        '2.16.840.1.101.3.4.3.1',
        '2.16.840.1.101.3.4.3.2',
        '2.16.840.1.101.3.4.3.3',
        '2.16.840.1.101.3.4.3.4',
        '2.16.840.1.101.3.4.3.5',
        '2.16.840.1.101.3.4.3.6',
        '2.16.840.1.101.3.4.3.7',
        '2.16.840.1.101.3.4.3.8',
        // Hash algorithms
        '1.3.14.3.2.26',
        '2.16.840.1.101.3.4.2.1',
        '2.16.840.1.101.3.4.2.2',
        '2.16.840.1.101.3.4.2.3',
        '2.16.840.1.101.3.4.2.4',
        '2.16.840.1.101.3.4.2.5',
        '2.16.840.1.101.3.4.2.6',
        '2.16.840.1.101.3.4.2.7',
        '2.16.840.1.101.3.4.2.8',
        '2.16.840.1.101.3.4.2.9',
        '2.16.840.1.101.3.4.2.10',
    ];

    /** Minimum key size for RSA and DSA */
    private const MIN_KEY_BITS = 1024;

    /** Allowed elliptic curves */
    private const ALLOWED_CURVES = ['prime256v1', 'secp384r1', 'secp521r1'];

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * @param string $certPem User certificate
     * @param string[] $trustedCaPems Trusted CA certificates
     * @throws ValidationException
     */
    public function validate(string $certPem, array $trustedCaPems): void
    {
        $certificate = $this->readCertificate($certPem);
        if ($certificate === null) {
            throw new ValidationException('Failed to parse certificate');
        }

        $defect = $this->findValidityDefect($certificate)
            ?? $this->findKeyDefect($certificate)
            ?? $this->findSignatureDefect($certificate)
            ?? $this->findExtensionDefect($certificate);
        if ($defect !== null) {
            throw new ValidationException('Certificate ' . $defect);
        }

        $caDefects = [];
        if (!$this->hasPathToRoot([$certificate], $this->readCaCertificates($trustedCaPems), $caDefects)) {
            $message = 'Certificate is not signed by a trusted CA';
            if ($caDefects !== []) {
                $message .= ': ' . implode('; ', array_unique($caDefects));
            }

            throw new ValidationException($message);
        }
    }

    /**
     * Look for a valid path to a root, trying every matching CA certificate.
     *
     * @param non-empty-list<ParsedCertificate> $path Certificates found so far, the user certificate first
     * @param list<ParsedCertificate> $cas
     * @param string[] $caDefects Reasons why CA certificates were not accepted
     */
    private function hasPathToRoot(array $path, array $cas, array &$caDefects): bool
    {
        $pathCas = array_slice($path, 1);
        foreach ($this->findIssuers($path[count($path) - 1], $cas) as $ca) {
            if (in_array($ca['fingerprint'], array_column($pathCas, 'fingerprint'), true)) {
                continue;
            }

            if (count($pathCas) === self::MAX_CA_CERTIFICATES) {
                $caDefects[] = sprintf('the chain has more than %d CA certificates', self::MAX_CA_CERTIFICATES);

                return false;
            }

            $isRoot = $this->isRoot($ca, $cas);
            $defect = $this->findValidityDefect($ca) ?? $this->findKeyDefect($ca);
            if ($defect === null && !$isRoot) {
                $defect = $this->findSignatureDefect($ca)
                    ?? $this->findExtensionDefect($ca)
                    ?? $this->findIssuingDefect($ca, $path);
            }

            if ($defect !== null) {
                $caDefects[] = sprintf('CA certificate %s %s', $ca['name'], $defect);

                continue;
            }

            if ($isRoot || $this->hasPathToRoot([...$path, $ca], $cas, $caDefects)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param ParsedCertificate $certificate
     * @param list<ParsedCertificate> $cas
     * @return list<ParsedCertificate>
     */
    private function findIssuers(array $certificate, array $cas): array
    {
        return array_values(array_filter($cas, fn (array $ca): bool => $this->isIssuedBy($certificate, $ca)));
    }

    /**
     * @param ParsedCertificate $certificate
     * @param ParsedCertificate $ca
     */
    private function isIssuedBy(array $certificate, array $ca): bool
    {
        return $certificate['issuer'] === $ca['subject']
            && openssl_x509_verify($certificate['x509'], $ca['x509']) === 1;
    }

    /**
     * @param ParsedCertificate $ca
     * @param list<ParsedCertificate> $cas
     */
    private function isRoot(array $ca, array $cas): bool
    {
        return $this->isIssuedBy($ca, $ca) || $this->findIssuers($ca, $cas) === [];
    }

    /**
     * @param ParsedCertificate $certificate
     */
    private function findValidityDefect(array $certificate): ?string
    {
        $now = time();

        return match (true) {
            $certificate['validFrom'] > $now => 'is not yet valid',
            $certificate['validTo'] < $now => 'has expired',
            default => null,
        };
    }

    /**
     * @param ParsedCertificate $certificate
     */
    private function findKeyDefect(array $certificate): ?string
    {
        if ($certificate['keyType'] === OPENSSL_KEYTYPE_EC) {
            return in_array($certificate['curve'], self::ALLOWED_CURVES, true)
                ? null
                : 'has an elliptic curve key that is not on P-256, P-384 or P-521';
        }

        // PHP reports -1 for key types it does not know. The remaining types have a fixed size
        $hasVariableSize = in_array($certificate['keyType'], [OPENSSL_KEYTYPE_RSA, OPENSSL_KEYTYPE_DSA, -1], true);

        return $hasVariableSize && $certificate['keyBits'] < self::MIN_KEY_BITS
            ? sprintf('has a %d-bit key, which is too short', $certificate['keyBits'])
            : null;
    }

    /**
     * @param ParsedCertificate $certificate
     */
    private function findSignatureDefect(array $certificate): ?string
    {
        $notAllowed = array_diff($certificate['signatureAlgorithms'], self::ALLOWED_SIGNATURE_ALGORITHMS);

        return $notAllowed === []
            ? null
            : sprintf('is signed with the algorithm %s, which is not allowed', implode(' and ', array_unique($notAllowed)));
    }

    /**
     * @param ParsedCertificate $certificate
     */
    private function findExtensionDefect(array $certificate): ?string
    {
        $oids = array_column($certificate['extensions'], 'oid');
        foreach (array_count_values($oids) as $oid => $count) {
            if ($count > 1) {
                return sprintf('contains the extension %s more than once', $oid);
            }
        }

        foreach ($certificate['extensions'] as $extension) {
            if ($extension['critical'] && !in_array($extension['oid'], self::SUPPORTED_CRITICAL_EXTENSIONS, true)) {
                return sprintf('contains an unsupported critical extension %s', $extension['oid']);
            }
        }

        return null;
    }

    /**
     * Check that a CA certificate is allowed to issue the certificates below it.
     *
     * @param ParsedCertificate $ca
     * @param non-empty-list<ParsedCertificate> $issued Certificates below the CA, the user certificate first
     */
    private function findIssuingDefect(array $ca, array $issued): ?string
    {
        $basicConstraints = $this->findExtensionValue($ca, self::OID_BASIC_CONSTRAINTS);
        if (!is_array($basicConstraints) || ($basicConstraints['cA'] ?? false) !== true) {
            return 'is not a CA certificate';
        }

        $keyUsage = $this->findExtensionValue($ca, self::OID_KEY_USAGE);
        if ($this->hasExtension($ca, self::OID_KEY_USAGE) && (!is_array($keyUsage) || !in_array('keyCertSign', $keyUsage, true))) {
            return 'has a key usage without keyCertSign';
        }

        // Self-issued CA certificates are not counted (RFC 5280)
        $issuedCas = array_filter(
            array_slice($issued, 1),
            static fn (array $issuedCa): bool => $issuedCa['subject'] !== $issuedCa['issuer'],
        );

        $maxPathLength = $basicConstraints['pathLenConstraint'] ?? null;
        if (
            $maxPathLength !== null
            && (!$maxPathLength instanceof BigInteger || $maxPathLength->compare(new BigInteger(count($issuedCas))) < 0)
        ) {
            return 'has a path length constraint that the chain exceeds';
        }

        if (!$this->hasExtension($ca, self::OID_NAME_CONSTRAINTS)) {
            return null;
        }

        $nameConstraints = NameConstraints::fromExtension($this->findExtensionValue($ca, self::OID_NAME_CONSTRAINTS));
        if ($nameConstraints === null) {
            return 'has name constraints that are not supported';
        }

        foreach ([$issued[0], ...$issuedCas] as $certificate) {
            $subjectAltName = $this->hasExtension($certificate, self::OID_SUBJECT_ALT_NAME)
                ? $this->findExtensionValue($certificate, self::OID_SUBJECT_ALT_NAME)
                : [];
            if (!$nameConstraints->allow($certificate['distinguishedName'], $subjectAltName)) {
                // The message must not contain personal data
                return 'has name constraints that the chain violates';
            }
        }

        return null;
    }

    /**
     * @param ParsedCertificate $certificate
     */
    private function hasExtension(array $certificate, string $oid): bool
    {
        return in_array($oid, array_column($certificate['extensions'], 'oid'), true);
    }

    /**
     * @param ParsedCertificate $certificate
     */
    private function findExtensionValue(array $certificate, string $oid): mixed
    {
        foreach ($certificate['extensions'] as $extension) {
            if ($extension['oid'] === $oid) {
                return $extension['value'];
            }
        }

        return null;
    }

    /**
     * @param string[] $pems
     * @return list<ParsedCertificate>
     */
    private function readCaCertificates(array $pems): array
    {
        $cas = [];
        foreach ($pems as $pem) {
            $ca = $this->readCertificate($pem);
            if ($ca === null) {
                $this->logger->warning('Skipping a trusted CA certificate that cannot be read');

                continue;
            }

            $cas[$ca['fingerprint']] = $ca;
        }

        return array_values($cas);
    }

    /**
     * Read a certificate with OpenSSL, and the details that it does not report with phpseclib.
     *
     * @return ParsedCertificate|null
     */
    private function readCertificate(string $pem): ?array
    {
        // Unreadable input is handled by the caller
        $x509 = @openssl_x509_read($pem);
        $publicKey = $x509 === false ? false : @openssl_pkey_get_public($x509);
        $keyDetails = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
        if ($x509 === false || $keyDetails === false) {
            return null;
        }

        $info = openssl_x509_parse($x509);
        $fingerprint = openssl_x509_fingerprint($x509, 'sha256');
        if ($info === false || $fingerprint === false || !openssl_x509_export($x509, $exportedPem)) {
            return null;
        }

        try {
            // Both libraries must read the same certificate
            $parsed = (new X509())->loadX509($exportedPem);
            if (!is_array($parsed)) {
                return null;
            }

            $signatureAlgorithms = $this->readSignatureAlgorithms($parsed['signatureAlgorithm']);
            $subject = $this->normalizeName($parsed['tbsCertificate']['subject']);
            $issuer = $this->normalizeName($parsed['tbsCertificate']['issuer']);
        } catch (\Throwable) {
            return null;
        }

        $extensions = [];
        foreach ($parsed['tbsCertificate']['extensions'] ?? [] as $extension) {
            $extensions[] = [
                'oid' => ASN1::getOID($extension['extnId']),
                'critical' => $extension['critical'],
                'value' => $extension['extnValue'],
            ];
        }

        return [
            'x509' => $x509,
            'fingerprint' => $fingerprint,
            'signatureAlgorithms' => $signatureAlgorithms,
            'keyType' => $keyDetails['type'],
            'keyBits' => $keyDetails['bits'],
            'curve' => $keyDetails['ec']['curve_name'] ?? null,
            'name' => $info['name'],
            'distinguishedName' => $parsed['tbsCertificate']['subject'],
            'subject' => $subject,
            'issuer' => $issuer,
            'validFrom' => $info['validFrom_time_t'],
            'validTo' => $info['validTo_time_t'],
            'extensions' => $extensions,
        ];
    }

    /**
     * Normalize a name for comparison, ignoring letter case and spacing.
     *
     * @param array<string, mixed> $name
     */
    private function normalizeName(array $name): string
    {
        return (string) (new X509())->getDN(X509::DN_CANON, $name);
    }

    /**
     * @param array{algorithm: string, parameters?: mixed} $signatureAlgorithm
     * @return list<string> OID of the signature algorithm, or of the hash algorithms for RSASSA-PSS
     */
    private function readSignatureAlgorithms(array $signatureAlgorithm): array
    {
        $oid = ASN1::getOID($signatureAlgorithm['algorithm']);
        $parameters = $signatureAlgorithm['parameters'] ?? null;
        if ($oid !== self::OID_RSASSA_PSS || !$parameters instanceof Element) {
            return [$oid];
        }

        // Missing parameters have default values
        $pss = $this->decode($parameters, RSASSA_PSS_params::MAP);
        $algorithms = isset($pss['hashAlgorithm']) ? [$pss['hashAlgorithm']['algorithm']] : [];
        if (isset($pss['maskGenAlgorithm'])) {
            $algorithms[] = $this->decode($pss['maskGenAlgorithm']['parameters'], HashAlgorithm::MAP)['algorithm'];
        }

        return array_map(ASN1::getOID(...), $algorithms);
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    private function decode(Element $element, array $map): array
    {
        $decoded = ASN1::decodeBER($element->element);
        $value = is_array($decoded) ? ASN1::asn1map($decoded[0], $map) : null;
        if (!is_array($value)) {
            throw new \UnexpectedValueException('Unexpected ASN.1 structure');
        }

        return $value;
    }
}
