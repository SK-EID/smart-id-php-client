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

use phpseclib3\File\X509;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sk\SmartId\Validation\NameConstraints;

class NameConstraintsTest extends TestCase
{
    private const PERSON = ['C' => 'EE', 'O' => 'Test', 'CN' => 'TESTNUMBER,OK'];

    /**
     * @return array<string, array{string, array<string, string>, string|null, bool}>
     */
    public static function nameProvider(): array
    {
        $ee = ['C' => 'EE', 'CN' => 'TESTNUMBER,OK'];
        $withEmail = $ee + ['emailAddress' => 'ok@example.com'];
        $host = ['C' => 'EE', 'CN' => 'www.example.com'];
        $subnet = 'IP:10.0.0.0/255.0.0.0';

        return [
            'permitted directory' => ['permitted;dirName:dn_ee', self::PERSON, null, true],
            'permitted directory, other case and spacing' => [
                'permitted;dirName:dn_ee_test',
                ['C' => 'EE', 'O' => ' TEST ', 'CN' => 'A'],
                null,
                true,
            ],
            'outside the permitted directory' => ['permitted;dirName:dn_ee_test', $ee, null, false],
            'only begins like the permitted directory' => [
                'permitted;dirName:dn_ee_test',
                ['C' => 'EE', 'O' => 'Testing', 'CN' => 'A'],
                null,
                false,
            ],
            'one of two permitted directories' => [
                'permitted;dirName:dn_ee_test, permitted;dirName:dn_ee',
                $ee,
                null,
                true,
            ],
            'excluded directory' => ['excluded;dirName:dn_ee_test', self::PERSON, null, false],
            'outside the excluded directory' => ['excluded;dirName:dn_ee_test', $ee, null, true],
            'excluded within permitted directory' => [
                'permitted;dirName:dn_ee, excluded;dirName:dn_ee_test',
                self::PERSON,
                null,
                false,
            ],
            'alternative directory name' => ['excluded;dirName:dn_ee_test', $ee, 'dirName:dn_ee_test', false],

            'name of a type without constraints' => ['permitted;DNS:example.com', $ee, 'email:ok@other.org', true],
            'permitted host' => ['permitted;DNS:example.com', $ee, 'DNS:EXAMPLE.com', true],
            'permitted subdomain' => ['permitted;DNS:example.com', $ee, 'DNS:a.example.com', true],
            'not a subdomain' => ['permitted;DNS:example.com', $ee, 'DNS:badexample.com', false],
            'one host is not permitted' => [
                'permitted;DNS:example.com',
                $ee,
                'DNS:example.com, DNS:other.org',
                false,
            ],
            'domain without its host' => ['permitted;DNS:.example.com', $ee, 'DNS:example.com', false],
            'excluded subdomain' => ['excluded;DNS:example.com', $ee, 'DNS:a.example.com', false],
            'wildcard for an excluded host' => ['excluded;DNS:a.example.com', $ee, 'DNS:*.example.com', false],
            'wildcard for other hosts' => ['excluded;DNS:a.b.example.com', $ee, 'DNS:*.example.com', true],
            'host as common name' => ['excluded;DNS:example.com', $host, null, false],
            'host as common name, but another in alternative names' => [
                'excluded;DNS:example.com',
                $host,
                'DNS:other.org',
                true,
            ],
            'common name that is not a host' => ['permitted;DNS:example.com', $ee, null, true],

            'mailbox of the permitted host' => ['permitted;email:example.com', $ee, 'email:ok@example.com', true],
            'mailbox of a subdomain' => ['permitted;email:example.com', $ee, 'email:ok@a.example.com', false],
            'mailbox within the permitted domain' => [
                'permitted;email:.example.com',
                $ee,
                'email:ok@a.example.com',
                true,
            ],
            'permitted mailbox' => ['permitted;email:ok@example.com', $ee, 'email:OK@example.com', true],
            'other mailbox' => ['permitted;email:ok@example.com', $ee, 'email:not-ok@example.com', false],
            'e-mail address in the subject' => ['excluded;email:example.com', $withEmail, null, false],
            'e-mail address in the subject, with alternative names' => [
                'excluded;email:example.com',
                $withEmail,
                'DNS:example.com',
                true,
            ],

            'address within the subnet' => ["permitted;{$subnet}", $ee, 'IP:10.1.2.3', true],
            'address outside the subnet' => ["permitted;{$subnet}", $ee, 'IP:11.1.2.3', false],
            // The first byte is the same
            'address of the other IP version' => ["permitted;{$subnet}", $ee, 'IP:a01::1', false],
            'excluded address' => ["excluded;{$subnet}", $ee, 'IP:10.1.2.3', false],
            'address as common name' => ["excluded;{$subnet}", ['CN' => '10.1.2.3'], null, false],

            'URI of the permitted host' => [
                'permitted;URI:example.com',
                $ee,
                'URI:https://Example.com:8443/a',
                true,
            ],
            'URI of a subdomain' => ['permitted;URI:example.com', $ee, 'URI:https://a.example.com', false],
            'URI within the permitted domain' => ['permitted;URI:.example.com', $ee, 'URI:https://a.example.com', true],
            'URI without a host' => ['excluded;URI:example.com', $ee, 'URI:urn:isbn:1', false],

            'type that cannot be compared, permitted' => ['permitted;RID:1.2.3', $ee, 'RID:1.2.3', false],
            'type that cannot be compared, excluded' => ['excluded;RID:1.2.3', $ee, 'RID:1.2.4', false],

            // As in the bundled CA certificates
            'constraints of the Smart-ID CA certificates' => [
                'excluded;DNS:\"\", excluded;IP:0.0.0.0/0.0.0.0, excluded;IP:::/::',
                ['C' => 'EE', 'CN' => 'MARIA', 'serialNumber' => 'PNOEE-30303039914'],
                'dirName:dn_ee',
                true,
            ],
        ];
    }

    /**
     * @param array<string, string> $subject
     */
    #[Test]
    #[DataProvider('nameProvider')]
    public function checksNames(string $constraints, array $subject, ?string $subjectAltName, bool $allowed): void
    {
        $ca = IssuedCertificate::issueCa('Root', extensions: ['nameConstraints' => $constraints]);
        $certificate = IssuedCertificate::issue(
            $subject,
            $subjectAltName === null ? ['basicConstraints' => 'CA:FALSE'] : ['subjectAltName' => $subjectAltName],
            $ca,
            keyName: 'user',
        );

        $parsed = self::parse($certificate);
        $nameConstraints = NameConstraints::fromExtension(self::parse($ca)['extensions'][0]['extnValue']);

        $this->assertNotNull($nameConstraints);
        $this->assertSame($allowed, $nameConstraints->allow(
            $parsed['subject'],
            $subjectAltName === null ? [] : $parsed['extensions'][0]['extnValue'],
        ));
    }

    #[Test]
    public function doesNotAllowUnreadableAlternativeNames(): void
    {
        $constraints = NameConstraints::fromExtension(['excludedSubtrees' => [['base' => ['iPAddress' => ['10.0.0.0', '255.0.0.0']]]]]);
        $subject = self::parse(IssuedCertificate::issueCa('Root'))['subject'];

        $this->assertNotNull($constraints);
        $this->assertTrue($constraints->allow($subject, []));
        $this->assertFalse($constraints->allow($subject, null));
        $this->assertFalse($constraints->allow($subject, ['unexpected']));
        $this->assertFalse($constraints->allow($subject, [['iPAddress' => false]]));
    }

    #[Test]
    public function checksEveryAttributeOfTheSubject(): void
    {
        $constraints = NameConstraints::fromExtension(['excludedSubtrees' => [['base' => ['dNSName' => 'example.com']]]]);
        $attribute = static fn (string $type, string $value): array => ['type' => $type, 'value' => ['utf8String' => $value]];
        $subject = ['rdnSequence' => [[
            $attribute('id-at-surname', 'TESTNUMBER'),
            $attribute('id-at-commonName', 'www.example.com'),
        ]]];

        $this->assertNotNull($constraints);
        $this->assertFalse($constraints->allow($subject, []));
        $this->assertTrue($constraints->allow(['rdnSequence' => []], []));
    }

    #[Test]
    public function checksEveryEmailAddressAndTheLastCommonName(): void
    {
        $constraints = NameConstraints::fromExtension(['excludedSubtrees' => [
            ['base' => ['dNSName' => 'example.com']],
            ['base' => ['rfc822Name' => 'example.com']],
        ]]);
        $this->assertNotNull($constraints);

        $isAllowed = static fn (string $type, string ...$values): bool => $constraints->allow(['rdnSequence' => array_map(
            static fn (string $value): array => [['type' => $type, 'value' => ['utf8String' => $value]]],
            array_values($values),
        )], []);

        $this->assertFalse($isAllowed('pkcs-9-at-emailAddress', 'ok@example.org', 'ok@example.com'));
        $this->assertFalse($isAllowed('pkcs-9-at-emailAddress', 'ok@example.com', 'ok@example.org'));
        $this->assertFalse($isAllowed('id-at-commonName', 'TESTNUMBER,OK', 'www.example.com'));
        $this->assertTrue($isAllowed('id-at-commonName', 'www.example.com', 'TESTNUMBER,OK'));
    }

    #[Test]
    public function readsAttributesInEveryStringType(): void
    {
        $constraints = NameConstraints::fromExtension(['excludedSubtrees' => [
            ['base' => ['dNSName' => 'example.com']],
            ['base' => ['rfc822Name' => 'example.com']],
        ]]);
        $this->assertNotNull($constraints);

        $isAllowed = static fn (string $type, string $stringType, string $value): bool
            => $constraints->allow(['rdnSequence' => [[['type' => $type, 'value' => [$stringType => $value]]]]], []);
        $utf16 = static fn (string $value): string => mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');

        foreach (['id-at-commonName' => 'www.%s', 'pkcs-9-at-emailAddress' => 'ok@%s'] as $type => $format) {
            $excluded = sprintf($format, 'example.com');
            $other = sprintf($format, 'example.org');

            $this->assertFalse($isAllowed($type, 'printableString', $excluded));
            $this->assertTrue($isAllowed($type, 'printableString', $other));
            $this->assertFalse($isAllowed($type, 'bmpString', $utf16($excluded)));
            $this->assertTrue($isAllowed($type, 'bmpString', $utf16($other)));
            $this->assertFalse($isAllowed($type, 'numericString', $other), 'An unreadable value may be an excluded one');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function parse(IssuedCertificate $certificate): array
    {
        return (new X509())->loadX509($certificate->pem)['tbsCertificate'];
    }
}
