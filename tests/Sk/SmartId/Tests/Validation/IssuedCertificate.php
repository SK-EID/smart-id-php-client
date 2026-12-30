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

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PrivateKey as RSAPrivateKey;
use phpseclib3\File\ASN1;
use phpseclib3\File\X509;

/**
 * Test certificate with its private key, able to issue other certificates.
 */
final class IssuedCertificate
{
    public const CA_EXTENSIONS = [
        'basicConstraints' => 'critical, CA:TRUE',
        'keyUsage' => 'critical, keyCertSign, cRLSign',
    ];

    public const USER_EXTENSIONS = [
        'basicConstraints' => 'CA:FALSE',
        'keyUsage' => 'critical, digitalSignature',
        'extendedKeyUsage' => '1.3.6.1.4.1.62306.5.7.0',
        'certificatePolicies' => '1.3.6.1.4.1.10015.17.2, 0.4.0.2042.1.2',
    ];

    /** @var array<string, \OpenSSLAsymmetricKey> Keys are shared, because generating them is slow */
    private static array $keys = [];

    private function __construct(
        public readonly string $pem,
        private readonly \OpenSSLAsymmetricKey $key,
    ) {
    }

    /**
     * @param array<string, string> $subject
     * @param array<string, string> $extensions In the OpenSSL configuration syntax, by name or OID
     * @param self|null $issuer Null for a self-signed certificate
     * @param string|null $keyName Certificates with the same key name share the key
     * @param int $keyType One of the OPENSSL_KEYTYPE_* constants
     * @param int|string $keySize Key size in bits, or curve name
     */
    public static function issue(
        array $subject,
        array $extensions,
        ?self $issuer = null,
        ?string $notBefore = null,
        ?string $notAfter = null,
        ?string $keyName = null,
        string $digest = 'sha256',
        int $keyType = OPENSSL_KEYTYPE_RSA,
        int|string $keySize = 2048,
    ): self {
        $key = self::key($keyName ?? implode(',', $subject), $keyType, $keySize);
        $issuerKey = $issuer === null ? $key : $issuer->key;

        $configFile = tempnam(sys_get_temp_dir(), 'cert_cfg_');
        $config = "[req]\ndistinguished_name = req_dn\n[req_dn]\n"
            . "[dn_ee]\nC = EE\n[dn_ee_test]\nC = EE\nO = Test\n[v3]\n";
        foreach ($extensions as $name => $value) {
            $config .= "{$name} = {$value}\n";
        }
        file_put_contents($configFile, $config);

        try {
            $options = ['config' => $configFile, 'digest_alg' => $digest, 'x509_extensions' => 'v3'];
            $csr = openssl_csr_new($subject, $key, $options);
            $certificate = openssl_csr_sign($csr, $issuer?->pem, $issuerKey, 1, $options, random_int(1, PHP_INT_MAX));
        } finally {
            unlink($configFile);
        }
        openssl_x509_export($certificate, $pem);

        if ($notBefore !== null || $notAfter !== null) {
            $pem = self::signAgain(
                $pem,
                $issuer->pem ?? $pem,
                $issuerKey,
                static fn (RSAPrivateKey $key): RSAPrivateKey => $key->withPadding(RSA::SIGNATURE_PKCS1),
                static function (X509 $certificate) use ($notBefore, $notAfter): void {
                    $certificate->setStartDate($notBefore ?? '-1 day');
                    $certificate->setEndDate($notAfter ?? '+1 day');
                },
            );
        }

        return new self($pem, $key);
    }

    /**
     * The same certificate with an RSASSA-PSS signature.
     */
    public function withPssSignature(self $issuer, string $hash, string $mgfHash): self
    {
        // Missing from phpseclib
        ASN1::loadOIDs(['id-md5' => '1.2.840.113549.2.5']);

        $pem = self::signAgain(
            $this->pem,
            $issuer->pem,
            $issuer->key,
            static fn (RSAPrivateKey $key): RSAPrivateKey => $key
                ->withPadding(RSA::SIGNATURE_PSS)
                ->withHash($hash)
                ->withMGFHash($mgfHash),
            static function (): void {
            },
        );

        return new self($pem, $this->key);
    }

    /**
     * The same certificate signed with MD5 under its old OID.
     */
    public function withOldMd5Signature(self $issuer): self
    {
        $sequence = static fn (string $content): string => "\x30" . ASN1::encodeLength(strlen($content)) . $content;
        $sha256WithRsa = (string) hex2bin('300d06092a864886f70d01010b0500');
        $oldMd5WithRsa = (string) hex2bin('300906052b0e0302030500');

        $der = (string) base64_decode($this->getBase64Der(), true);
        $signedPart = ASN1::decodeBER($der)[0]['content'][0];
        $content = substr(
            $der,
            $signedPart['start'] + $signedPart['headerlength'],
            $signedPart['length'] - $signedPart['headerlength'],
        );
        $signedPart = $sequence(str_replace($sha256WithRsa, $oldMd5WithRsa, $content));
        openssl_sign($signedPart, $signature, $issuer->key, OPENSSL_ALGO_MD5);
        $der = $sequence(
            $signedPart . $oldMd5WithRsa . "\x03" . ASN1::encodeLength(strlen($signature) + 1) . "\0" . $signature,
        );

        return new self(
            "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n",
            $this->key,
        );
    }

    /**
     * @param array<string, string> $extensions
     */
    public static function issueCa(
        string $name,
        ?self $issuer = null,
        array $extensions = self::CA_EXTENSIONS,
        ?string $notBefore = null,
        ?string $notAfter = null,
        ?string $keyName = null,
    ): self {
        return self::issue(['O' => 'Test', 'CN' => $name], $extensions, $issuer, $notBefore, $notAfter, $keyName);
    }

    /**
     * @param array<string, string> $extensions
     * @param array<string, string> $subject
     */
    public static function issueUser(
        self $issuer,
        array $extensions = self::USER_EXTENSIONS,
        array $subject = ['C' => 'EE', 'CN' => 'TESTNUMBER,CHAIN', 'serialNumber' => 'PNOEE-30303039914'],
        ?string $notBefore = null,
        ?string $notAfter = null,
    ): self {
        return self::issue($subject, $extensions, $issuer, $notBefore, $notAfter, 'user');
    }

    public function getBase64Der(): string
    {
        return str_replace(['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----', "\r", "\n"], '', $this->pem);
    }

    public function getKeyPem(): string
    {
        openssl_pkey_export($this->key, $keyPem);

        return $keyPem;
    }

    /**
     * Sign the certificate again with phpseclib, for what the OpenSSL extension cannot set.
     *
     * @param \Closure(RSAPrivateKey): RSAPrivateKey $configureKey
     * @param \Closure(X509): void $changeCertificate
     */
    private static function signAgain(
        string $pem,
        string $issuerPem,
        \OpenSSLAsymmetricKey $issuerKey,
        \Closure $configureKey,
        \Closure $changeCertificate,
    ): string {
        openssl_pkey_export($issuerKey, $issuerKeyPem);
        $signingKey = PublicKeyLoader::load($issuerKeyPem);
        assert($signingKey instanceof RSAPrivateKey);

        $issuer = new X509();
        $issuer->loadX509($issuerPem);
        $issuer->setPrivateKey($configureKey($signingKey->withHash('sha256')));

        $certificate = new X509();
        $certificate->loadX509($pem);
        $changeCertificate($certificate);

        return $certificate->saveX509($certificate->sign($issuer, $certificate));
    }

    private static function key(string $name, int $type, int|string $size): \OpenSSLAsymmetricKey
    {
        return self::$keys["{$name}/{$type}/{$size}"] ??= openssl_pkey_new(
            ['private_key_type' => $type] + (is_int($size) ? ['private_key_bits' => $size] : ['curve_name' => $size]),
        );
    }
}
