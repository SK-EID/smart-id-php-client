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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Sk\SmartId\Exception\ValidationException;
use Sk\SmartId\Validation\CertificateChainValidator;

class CertificateChainValidatorTest extends TestCase
{
    private const NOT_TRUSTED = 'Certificate is not signed by a trusted CA';

    /**
     * @param IssuedCertificate[] $cas
     */
    private static function validate(IssuedCertificate $user, array $cas): void
    {
        (new CertificateChainValidator(new NullLogger()))->validate(
            $user->pem,
            array_map(static fn (IssuedCertificate $ca): string => $ca->pem, $cas),
        );
    }

    /**
     * @param IssuedCertificate[] $cas
     */
    private function assertTrusted(IssuedCertificate $user, array $cas): void
    {
        self::validate($user, $cas);
        $this->addToAssertionCount(1);
    }

    /**
     * @param IssuedCertificate[] $cas
     */
    private function assertRejected(string $expectedMessage, IssuedCertificate $user, array $cas): void
    {
        try {
            self::validate($user, $cas);
        } catch (ValidationException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());

            return;
        }

        $this->fail('Expected the chain to be rejected with: ' . $expectedMessage);
    }

    /**
     * A chain of the given number of CA certificates, the root first.
     *
     * @return non-empty-list<IssuedCertificate>
     */
    private static function issueCaChain(int $length): array
    {
        $cas = [IssuedCertificate::issueCa('Root')];
        for ($i = 1; $i < $length; $i++) {
            $cas[] = IssuedCertificate::issueCa('Intermediate ' . $i, $cas[$i - 1]);
        }

        return $cas;
    }

    #[Test]
    public function acceptsChainThroughIntermediateToRoot(): void
    {
        [$root, $intermediate] = self::issueCaChain(2);
        $user = IssuedCertificate::issueUser($intermediate);

        $this->assertTrusted($user, [$root, $intermediate]);
        $this->assertTrusted($user, [$intermediate, $root]);
    }

    #[Test]
    public function acceptsUserCertificateIssuedByRoot(): void
    {
        $root = IssuedCertificate::issueCa('Root');

        $this->assertTrusted(IssuedCertificate::issueUser($root), [$root]);
    }

    #[Test]
    public function acceptsCaWhoseOwnIssuerIsNotConfigured(): void
    {
        [, $intermediate] = self::issueCaChain(2);

        $this->assertTrusted(IssuedCertificate::issueUser($intermediate), [$intermediate]);
    }

    #[Test]
    public function rejectsWhenOnlyTheRootIsConfigured(): void
    {
        [$root, $intermediate] = self::issueCaChain(2);

        $this->assertRejected(self::NOT_TRUSTED, IssuedCertificate::issueUser($intermediate), [$root]);
    }

    #[Test]
    public function rejectsIssuerThatOnlySharesTheNameOfTheTrustedCa(): void
    {
        $trusted = IssuedCertificate::issueCa('Root');
        $rogue = IssuedCertificate::issueCa('Root', keyName: 'rogue');

        $this->assertRejected(self::NOT_TRUSTED, IssuedCertificate::issueUser($rogue), [$trusted]);
    }

    #[Test]
    public function rejectsIssuerThatOnlySharesTheKeyOfTheTrustedCa(): void
    {
        $trusted = IssuedCertificate::issueCa('Root', keyName: 'shared');
        $renamed = IssuedCertificate::issueCa('Other', keyName: 'shared');

        $this->assertRejected(self::NOT_TRUSTED, IssuedCertificate::issueUser($renamed), [$trusted]);
    }

    #[Test]
    public function rejectsCertificateIssuedByAnotherUserCertificate(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $user = IssuedCertificate::issueUser($root);
        $forged = IssuedCertificate::issue(['CN' => 'Forged'], IssuedCertificate::USER_EXTENSIONS, $user);

        $this->assertRejected(self::NOT_TRUSTED, $forged, [$root]);
        $this->assertRejected(
            self::NOT_TRUSTED . ': CA certificate /C=EE/CN=TESTNUMBER,CHAIN/serialNumber=PNOEE-30303039914 '
            . 'is not a CA certificate',
            $forged,
            [$root, $user],
        );
    }

    #[Test]
    public function rejectsUserCertificateOutsideItsValidityPeriod(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $expired = IssuedCertificate::issueUser($root, notBefore: '-2 days', notAfter: '-1 minute');
        $future = IssuedCertificate::issueUser($root, notBefore: '+1 minute', notAfter: '+2 days');

        $this->assertRejected('Certificate has expired', $expired, [$root]);
        $this->assertRejected('Certificate is not yet valid', $future, [$root]);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function invalidPeriodProvider(): array
    {
        return [
            'expired' => ['-2 years', '-1 minute', 'has expired'],
            'not yet valid' => ['+1 minute', '+2 years', 'is not yet valid'],
        ];
    }

    #[Test]
    #[DataProvider('invalidPeriodProvider')]
    public function rejectsCaCertificateOutsideItsValidityPeriod(string $from, string $to, string $defect): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $invalidRoot = IssuedCertificate::issueCa('Root', notBefore: $from, notAfter: $to);
        $intermediate = IssuedCertificate::issueCa('Intermediate', $root);
        $invalidIntermediate = IssuedCertificate::issueCa('Intermediate', $root, notBefore: $from, notAfter: $to);
        $user = IssuedCertificate::issueUser($intermediate);

        $rootMessage = self::NOT_TRUSTED . ': CA certificate /O=Test/CN=Root ' . $defect;
        $intermediateMessage = self::NOT_TRUSTED . ': CA certificate /O=Test/CN=Intermediate ' . $defect;

        $this->assertRejected($rootMessage, $user, [$invalidRoot, $intermediate]);
        $this->assertRejected($rootMessage, IssuedCertificate::issueUser($root), [$invalidRoot]);
        $this->assertRejected($intermediateMessage, $user, [$root, $invalidIntermediate]);
        $this->assertRejected($intermediateMessage, $user, [$invalidIntermediate]);
    }

    #[Test]
    public function acceptsRenewedCaThatSharesNameAndKeyWithExpiredOne(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $expiredRoot = IssuedCertificate::issueCa('Root', notBefore: '-2 years', notAfter: '-1 year');
        $intermediate = IssuedCertificate::issueCa('Intermediate', $root);
        $expiredIntermediate = IssuedCertificate::issueCa(
            'Intermediate',
            $root,
            notBefore: '-2 years',
            notAfter: '-1 year',
        );
        $user = IssuedCertificate::issueUser($intermediate);

        $this->assertTrusted($user, [$expiredRoot, $expiredIntermediate, $root, $intermediate]);
        $this->assertTrusted($user, [$intermediate, $root, $expiredIntermediate, $expiredRoot]);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function intermediateNotAllowedToIssueProvider(): array
    {
        return [
            'cA is false' => [
                ['basicConstraints' => 'CA:FALSE', 'keyUsage' => 'keyCertSign'],
                'is not a CA certificate',
            ],
            'no basic constraints' => [
                ['keyUsage' => 'keyCertSign'],
                'is not a CA certificate',
            ],
            'key usage without keyCertSign' => [
                ['basicConstraints' => 'CA:TRUE', 'keyUsage' => 'cRLSign, digitalSignature'],
                'has a key usage without keyCertSign',
            ],
            'repeated extension' => [
                ['basicConstraints' => 'CA:TRUE', '2.5.29.19' => 'DER:30:03:01:01:FF'],
                'contains the extension 2.5.29.19 more than once',
            ],
            'unknown critical extension' => [
                IssuedCertificate::CA_EXTENSIONS + ['1.2.3.4' => 'critical, ASN1:UTF8String:x'],
                'contains an unsupported critical extension 1.2.3.4',
            ],
            'name constraints with a minimum distance' => [
                IssuedCertificate::CA_EXTENSIONS
                    + ['2.5.29.30' => 'DER:30:12:A0:10:30:0E:82:09:61:2E:65:78:61:6D:70:6C:65:80:01:01'],
                'has name constraints that are not supported',
            ],
            'empty name constraints' => [
                IssuedCertificate::CA_EXTENSIONS + ['2.5.29.30' => 'DER:30:00'],
                'has name constraints that are not supported',
            ],
            'unreadable name constraints' => [
                IssuedCertificate::CA_EXTENSIONS + ['2.5.29.30' => 'DER:04:01:00'],
                'has name constraints that are not supported',
            ],
            'critical name constraints' => [
                IssuedCertificate::CA_EXTENSIONS + ['nameConstraints' => 'critical, permitted;DNS:example.com'],
                'contains an unsupported critical extension 2.5.29.30',
            ],
        ];
    }

    /**
     * @param array<string, string> $extensions
     */
    #[Test]
    #[DataProvider('intermediateNotAllowedToIssueProvider')]
    public function rejectsIntermediateThatIsNotAllowedToIssue(array $extensions, string $defect): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $intermediate = IssuedCertificate::issueCa('Intermediate', $root, $extensions);

        $this->assertRejected(
            self::NOT_TRUSTED . ': CA certificate /O=Test/CN=Intermediate ' . $defect,
            IssuedCertificate::issueUser($intermediate),
            [$root, $intermediate],
        );
    }

    #[Test]
    public function acceptsIntermediateWithoutKeyUsage(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $intermediate = IssuedCertificate::issueCa('Intermediate', $root, ['basicConstraints' => 'CA:TRUE']);

        $this->assertTrusted(IssuedCertificate::issueUser($intermediate), [$root, $intermediate]);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function rootExtensionsProvider(): array
    {
        return [
            'no extensions of a CA' => [['subjectKeyIdentifier' => 'hash']],
            'repeated extension' => [['basicConstraints' => 'CA:TRUE', '2.5.29.19' => 'DER:30:03:01:01:FF']],
            'unknown critical extension' => [['1.2.3.4' => 'critical, ASN1:UTF8String:x']],
            'path length that the chain exceeds' => [['basicConstraints' => 'CA:TRUE, pathlen:0']],
            'name constraints that the chain violates' => [['nameConstraints' => 'excluded;dirName:dn_ee']],
        ];
    }

    /**
     * @param array<string, string> $extensions
     */
    #[Test]
    #[DataProvider('rootExtensionsProvider')]
    public function ignoresTheExtensionsOfTheRoot(array $extensions): void
    {
        $root = IssuedCertificate::issueCa('Root', extensions: $extensions);
        $intermediate = IssuedCertificate::issueCa('Intermediate', $root);

        $this->assertTrusted(IssuedCertificate::issueUser($intermediate), [$root, $intermediate]);
    }

    #[Test]
    public function checksPathLengthOfIntermediates(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $withPathLength = static fn (int $length): IssuedCertificate => IssuedCertificate::issueCa(
            'Upper',
            $root,
            ['basicConstraints' => 'critical, CA:TRUE, pathlen:' . $length],
        );
        $lower = IssuedCertificate::issueCa(
            'Lower',
            $withPathLength(0),
            ['basicConstraints' => 'critical, CA:TRUE, pathlen:0'],
        );
        $user = IssuedCertificate::issueUser($lower);

        $this->assertTrusted($user, [$root, $withPathLength(1), $lower]);
        $this->assertRejected(
            self::NOT_TRUSTED . ': CA certificate /O=Test/CN=Upper has a path length constraint that the chain exceeds',
            $user,
            [$root, $withPathLength(0), $lower],
        );
    }

    #[Test]
    public function doesNotCountSelfIssuedCaTowardsPathLength(): void
    {
        // The CA certifies its own new key
        $root = IssuedCertificate::issueCa('Root');
        $oldKey = IssuedCertificate::issueCa('Upper', $root, ['basicConstraints' => 'CA:TRUE, pathlen:0']);
        $newKey = IssuedCertificate::issueCa('Upper', $oldKey, keyName: 'new key');

        $this->assertTrusted(IssuedCertificate::issueUser($newKey), [$root, $oldKey, $newKey]);
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function issuerNameProvider(): array
    {
        return [
            'other letter case' => [['O' => 'test', 'CN' => 'ROOT CA'], true],
            'other spacing' => [['O' => ' Test', 'CN' => 'Root  CA '], true],
            'other order' => [['CN' => 'Root CA', 'O' => 'Test'], false],
            'other value' => [['O' => 'Test', 'CN' => 'Root CB'], false],
            'parts swapped' => [['O' => 'Root CA', 'CN' => 'Test'], false],
            'without a part' => [['CN' => 'Root CA'], false],
        ];
    }

    /**
     * @param array<string, string> $issuerName
     */
    #[Test]
    #[DataProvider('issuerNameProvider')]
    public function comparesIssuerNameWithoutCaseAndSpacing(array $issuerName, bool $matches): void
    {
        $root = IssuedCertificate::issueCa('Root CA', keyName: 'root');
        $sameKey = IssuedCertificate::issue($issuerName, IssuedCertificate::CA_EXTENSIONS, keyName: 'root');
        $user = IssuedCertificate::issueUser($sameKey);

        if ($matches) {
            $this->assertTrusted($user, [$root]);
        } else {
            $this->assertRejected(self::NOT_TRUSTED, $user, [$root]);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rejectedDigestProvider(): array
    {
        return ['MD5' => ['md5', '1.2.840.113549.1.1.4'], 'RIPEMD-160' => ['ripemd160', '1.3.36.3.3.1.2']];
    }

    #[Test]
    #[DataProvider('rejectedDigestProvider')]
    public function rejectsSignatureAlgorithmThatIsNotAllowed(string $digest, string $oid): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $user = IssuedCertificate::issue(['CN' => 'User'], IssuedCertificate::USER_EXTENSIONS, $root, digest: $digest);
        $intermediate = IssuedCertificate::issue(
            ['CN' => 'Intermediate'],
            IssuedCertificate::CA_EXTENSIONS,
            $root,
            digest: $digest,
        );

        $defect = "is signed with the algorithm {$oid}, which is not allowed";
        $this->assertRejected("Certificate {$defect}", $user, [$root]);
        $this->assertRejected(
            self::NOT_TRUSTED . ": CA certificate /CN=Intermediate {$defect}",
            IssuedCertificate::issueUser($intermediate),
            [$root, $intermediate],
        );
    }

    #[Test]
    public function rejectsMd5UnderItsOldOid(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $user = IssuedCertificate::issueUser($root)->withOldMd5Signature($root);

        $this->assertSame(1, openssl_x509_verify($user->pem, $root->pem));
        $this->assertRejected(
            'Certificate is signed with the algorithm 1.3.14.3.2.3, which is not allowed',
            $user,
            [$root],
        );
    }

    /**
     * @return iterable<string, array{string, int, int|string}>
     */
    public static function acceptedDigestProvider(): iterable
    {
        $digests = [
            'sha1', 'sha224', 'sha256', 'sha384', 'sha512', 'sha3-224', 'sha3-256', 'sha3-384', 'sha3-512',
        ];
        foreach ($digests as $digest) {
            yield "RSA with {$digest}" => [$digest, OPENSSL_KEYTYPE_RSA, 2048];
            yield "ECDSA with {$digest}" => [$digest, OPENSSL_KEYTYPE_EC, 'prime256v1'];
        }
    }

    #[Test]
    #[DataProvider('acceptedDigestProvider')]
    public function acceptsAllowedSignatureAlgorithm(string $digest, int $keyType, int|string $keySize): void
    {
        $root = IssuedCertificate::issue(
            ['CN' => 'Root'],
            IssuedCertificate::CA_EXTENSIONS,
            keyType: $keyType,
            keySize: $keySize,
        );
        $user = IssuedCertificate::issue(['CN' => 'User'], IssuedCertificate::USER_EXTENSIONS, $root, digest: $digest);

        $this->assertTrusted($user, [$root]);
    }

    #[Test]
    public function checksTheHashAlgorithmsOfPssSignatures(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $user = IssuedCertificate::issueUser($root);
        $message = 'Certificate is signed with the algorithm 1.2.840.113549.2.5, which is not allowed';

        $hashes = [
            'sha1', 'sha224', 'sha256', 'sha384', 'sha512', 'sha512/224', 'sha512/256',
            'sha3-224', 'sha3-256', 'sha3-384', 'sha3-512',
        ];
        foreach ($hashes as $hash) {
            $this->assertTrusted($user->withPssSignature($root, $hash, $hash), [$root]);
        }
        $this->assertRejected($message, $user->withPssSignature($root, 'md5', 'sha256'), [$root]);
        $this->assertRejected($message, $user->withPssSignature($root, 'sha256', 'md5'), [$root]);
    }

    #[Test]
    public function doesNotCheckTheSignatureAlgorithmOfTheRoot(): void
    {
        $root = IssuedCertificate::issue(['CN' => 'Root'], IssuedCertificate::CA_EXTENSIONS, digest: 'md5');

        $this->assertTrusted(IssuedCertificate::issueUser($root), [$root]);
    }

    /**
     * @return array<string, array{int, int|string, string|null}>
     */
    public static function keyProvider(): array
    {
        $curveDefect = 'has an elliptic curve key that is not on P-256, P-384 or P-521';

        return [
            'short RSA key' => [OPENSSL_KEYTYPE_RSA, 1016, 'has a 1016-bit key, which is too short'],
            'shortest accepted RSA key' => [OPENSSL_KEYTYPE_RSA, 1024, null],
            'key on P-192' => [OPENSSL_KEYTYPE_EC, 'prime192v1', $curveDefect],
            'key on P-224' => [OPENSSL_KEYTYPE_EC, 'secp224r1', $curveDefect],
            'key on another 256-bit curve' => [OPENSSL_KEYTYPE_EC, 'secp256k1', $curveDefect],
            'key on P-256' => [OPENSSL_KEYTYPE_EC, 'prime256v1', null],
            'key on P-384' => [OPENSSL_KEYTYPE_EC, 'secp384r1', null],
            'key on P-521' => [OPENSSL_KEYTYPE_EC, 'secp521r1', null],
        ];
    }

    #[Test]
    #[DataProvider('keyProvider')]
    public function checksKeyOfEveryCertificate(int $type, int|string $size, ?string $defect): void
    {
        $issue = static fn (string $name, array $extensions, ?IssuedCertificate $issuer): IssuedCertificate
            => IssuedCertificate::issue(['CN' => $name], $extensions, $issuer, keyType: $type, keySize: $size);

        $root = IssuedCertificate::issueCa('Root');
        $user = $issue('User', IssuedCertificate::USER_EXTENSIONS, $root);
        $intermediate = $issue('Intermediate', IssuedCertificate::CA_EXTENSIONS, $root);
        $otherRoot = $issue('Other root', IssuedCertificate::CA_EXTENSIONS, null);
        $chains = [
            'Certificate' => [$user, [$root]],
            self::NOT_TRUSTED . ': CA certificate /CN=Intermediate' => [
                IssuedCertificate::issueUser($intermediate),
                [$root, $intermediate],
            ],
            self::NOT_TRUSTED . ': CA certificate /CN=Other root' => [
                IssuedCertificate::issueUser($otherRoot),
                [$otherRoot],
            ],
        ];

        foreach ($chains as $certificate => [$chainUser, $cas]) {
            if ($defect === null) {
                $this->assertTrusted($chainUser, $cas);
            } else {
                $this->assertRejected("{$certificate} {$defect}", $chainUser, $cas);
            }
        }
    }

    #[Test]
    public function appliesNameConstraintsToEveryCertificateBelow(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $upper = IssuedCertificate::issueCa(
            'Upper',
            $root,
            IssuedCertificate::CA_EXTENSIONS + ['nameConstraints' => 'permitted;dirName:dn_ee'],
        );
        $issueLower = static fn (array $subject): IssuedCertificate
            => IssuedCertificate::issue($subject, IssuedCertificate::CA_EXTENSIONS, $upper);
        $allowed = $issueLower(['C' => 'EE', 'CN' => 'Lower CA']);
        $forbidden = $issueLower(['C' => 'FI', 'CN' => 'Lower CA']);
        $selfIssued = IssuedCertificate::issueCa('Upper', $upper, keyName: 'new key');
        $finn = ['C' => 'FI', 'CN' => 'TESTNUMBER,CHAIN'];

        $message = self::NOT_TRUSTED . ': CA certificate /O=Test/CN=Upper has name constraints that the chain violates';
        $this->assertTrusted(IssuedCertificate::issueUser($allowed), [$root, $upper, $allowed]);
        $this->assertTrusted(IssuedCertificate::issueUser($selfIssued), [$root, $upper, $selfIssued]);
        $this->assertRejected($message, IssuedCertificate::issueUser($forbidden), [$root, $upper, $forbidden]);
        $this->assertRejected($message, IssuedCertificate::issueUser($allowed, subject: $finn), [$root, $upper, $allowed]);
        $this->assertRejected($message, IssuedCertificate::issueUser($upper, subject: $finn), [$root, $upper]);
    }

    #[Test]
    public function acceptsAtMostFiveCaCertificates(): void
    {
        $cas = self::issueCaChain(6);

        $this->assertTrusted(IssuedCertificate::issueUser($cas[4]), $cas);
        $this->assertRejected(
            self::NOT_TRUSTED . ': the chain has more than 5 CA certificates',
            IssuedCertificate::issueUser($cas[5]),
            $cas,
        );
    }

    #[Test]
    public function rejectsCaCertificatesThatOnlyCertifyEachOther(): void
    {
        $a = IssuedCertificate::issueCa('A');
        $b = IssuedCertificate::issueCa('B', $a);
        $aByB = IssuedCertificate::issueCa('A', $b);

        $this->assertRejected(self::NOT_TRUSTED, IssuedCertificate::issueUser($b), [$aByB, $b]);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function rejectedUserExtensionsProvider(): array
    {
        return [
            'repeated extension' => [
                ['2.5.29.37' => 'DER:30:0A:06:08:2B:06:01:05:05:07:03:02'],
                'Certificate contains the extension 2.5.29.37 more than once',
            ],
            'unknown critical extension' => [
                ['1.2.3.4' => 'critical, ASN1:UTF8String:x'],
                'Certificate contains an unsupported critical extension 1.2.3.4',
            ],
        ];
    }

    /**
     * @param array<string, string> $extensions
     */
    #[Test]
    #[DataProvider('rejectedUserExtensionsProvider')]
    public function rejectsUserCertificateExtensions(array $extensions, string $expectedMessage): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $user = IssuedCertificate::issueUser($root, IssuedCertificate::USER_EXTENSIONS + $extensions);

        $this->assertRejected($expectedMessage, $user, [$root]);
    }

    #[Test]
    public function acceptsSupportedCriticalAndUnknownNonCriticalExtensions(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $user = IssuedCertificate::issueUser($root, [
            'basicConstraints' => 'critical, CA:FALSE',
            'keyUsage' => 'critical, digitalSignature',
            'extendedKeyUsage' => 'critical, 1.3.6.1.4.1.62306.5.7.0',
            'certificatePolicies' => 'critical, 1.3.6.1.4.1.10015.17.2',
            'subjectAltName' => 'critical, DNS:example.com',
            '1.2.3.4' => 'ASN1:UTF8String:x',
        ]);

        $this->assertTrusted($user, [$root]);
    }

    #[Test]
    public function skipsUnreadableCaCertificatesWithoutRaisingPhpWarnings(): void
    {
        $root = IssuedCertificate::issueCa('Root');
        $user = IssuedCertificate::issueUser($root);
        $unreadable = [
            '',
            'not a certificate',
            "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n",
            substr($root->pem, 0, 400) . "\n-----END CERTIFICATE-----\n",
        ];
        $logger = new class () extends AbstractLogger {
            /** @var string[] */
            public array $levels = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->levels[] = $level;
            }
        };
        $validator = new CertificateChainValidator($logger);

        set_error_handler(static function (int $level, string $message): bool {
            // Ignore silenced errors
            if ((error_reporting() & $level) !== 0) {
                throw new \ErrorException($message);
            }

            return true;
        });

        try {
            $validator->validate($user->pem, [...$unreadable, $root->pem]);
            $this->assertSame(array_fill(0, count($unreadable), 'warning'), $logger->levels);

            $this->expectException(ValidationException::class);
            $this->expectExceptionMessage(self::NOT_TRUSTED);
            $validator->validate($user->pem, $unreadable);
        } finally {
            restore_error_handler();
        }
    }

    #[Test]
    public function rejectsUnreadableUserCertificate(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Failed to parse certificate');

        (new CertificateChainValidator(new NullLogger()))->validate('garbage', [IssuedCertificate::issueCa('Root')->pem]);
    }
}
