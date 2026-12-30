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

namespace Sk\SmartId\Tests\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sk\SmartId\Model\AuthenticationIdentity;

class AuthenticationIdentityTest extends TestCase
{
    #[Test]
    public function constructorSetsAllProperties(): void
    {
        $identity = new AuthenticationIdentity(
            givenName: 'John',
            surname: 'Doe',
            identityCode: '12345678901',
            country: 'EE',
        );

        $this->assertSame('John', $identity->getGivenName());
        $this->assertSame('Doe', $identity->getSurname());
        $this->assertSame('12345678901', $identity->getIdentityCode());
        $this->assertSame('EE', $identity->getCountry());
    }

    #[Test]
    public function gettersReturnCorrectValues(): void
    {
        $identity = new AuthenticationIdentity(
            givenName: 'Mari',
            surname: 'Maasikas',
            identityCode: '47101010033',
            country: 'LT',
        );

        $this->assertSame('Mari', $identity->getGivenName());
        $this->assertSame('Maasikas', $identity->getSurname());
        $this->assertSame('47101010033', $identity->getIdentityCode());
        $this->assertSame('LT', $identity->getCountry());
    }

    #[Test]
    public function getFullNameReturnsCombinedName(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '12345', 'EE');

        $this->assertSame('John Doe', $identity->getFullName());
    }

    #[Test]
    public function getDateOfBirthReturnsNullForNonBalticCountry(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '12345', 'FI');

        $this->assertNull($identity->getDateOfBirth());
    }

    #[Test]
    public function getDateOfBirthReturnsNullForShortIdentityCode(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '123', 'EE');

        $this->assertNull($identity->getDateOfBirth());
    }

    #[Test]
    public function getDateOfBirthReturnsNullForNonDigitIdentityCode(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', 'ABCDEFG', 'EE');

        $this->assertNull($identity->getDateOfBirth());
    }

    #[Test]
    public function getDateOfBirthReturnsCorrectDateFor1800sCentury(): void
    {
        // 1 = male, 1800s; 850101 = 1885-01-01
        $identity = new AuthenticationIdentity('John', 'Doe', '18501010001', 'EE');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1885-01-01', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthReturnsCorrectDateFor1900sCentury(): void
    {
        // 3 = male, 1900s; 900515 = 1990-05-15
        $identity = new AuthenticationIdentity('John', 'Doe', '39005150001', 'EE');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1990-05-15', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthReturnsCorrectDateFor2000sCentury(): void
    {
        // 5 = male, 2000s; 010101 = 2001-01-01
        $identity = new AuthenticationIdentity('John', 'Doe', '50101010001', 'EE');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('2001-01-01', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthReturnsCorrectDateFor2100sCentury(): void
    {
        // 7 = male, 2100s; 010101 = 2101-01-01
        $identity = new AuthenticationIdentity('John', 'Doe', '70101010001', 'EE');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('2101-01-01', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthReturnsNullForGenderCenturyDigit9(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '99005150001', 'EE');

        $this->assertNull($identity->getDateOfBirth());
    }

    #[Test]
    public function getDateOfBirthReturnsNullForGenderCenturyDigit0(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '09005150001', 'EE');

        $this->assertNull($identity->getDateOfBirth());
    }

    #[Test]
    public function getDateOfBirthReturnsNullForInvalidDate(): void
    {
        // 3 = male, 1900s; 001301 = invalid month 13
        $identity = new AuthenticationIdentity('John', 'Doe', '30013010001', 'EE');

        $this->assertNull($identity->getDateOfBirth());
    }

    #[Test]
    public function getDateOfBirthWorksForLatviaOldFormat(): void
    {
        // Old LV format: DDMMYY-CXXXX, century indicator at position 7 (1=19xx)
        $identity = new AuthenticationIdentity('John', 'Doe', '150590-10001', 'LV');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1990-05-15', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthWorksForLatviaOldFormat18xx(): void
    {
        // Old LV format with century indicator 0 = 18xx
        $identity = new AuthenticationIdentity('John', 'Doe', '010185-00001', 'LV');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1885-01-01', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthWorksForLatviaOldFormat20xx(): void
    {
        // Old LV format with century indicator 2 = 20xx
        $identity = new AuthenticationIdentity('John', 'Doe', '010101-20001', 'LV');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('2001-01-01', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthReturnsNullForLatviaNewFormat(): void
    {
        // New LV codes start with 32-39 and don't carry DOB
        $identity = new AuthenticationIdentity('John', 'Doe', '329999-00007', 'LV');

        $this->assertNull($identity->getDateOfBirth());
    }

    #[Test]
    public function getDateOfBirthReturnsCertDobForNonBalticCountry(): void
    {
        $certDob = new \DateTimeImmutable('1990-05-15');
        $identity = new AuthenticationIdentity('John', 'Doe', '12345', 'FI', $certDob);

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1990-05-15', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthReturnsCertDobForLatviaNewFormat(): void
    {
        // New LV code can't parse DOB from code, but cert has it
        $certDob = new \DateTimeImmutable('1985-07-20');
        $identity = new AuthenticationIdentity('John', 'Doe', '329999-00007', 'LV', $certDob);

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1985-07-20', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthPreferssCertDobOverIdentityCode(): void
    {
        // Cert DOB should take priority over identity code parsing
        $certDob = new \DateTimeImmutable('1991-01-01');
        $identity = new AuthenticationIdentity('John', 'Doe', '39005150001', 'EE', $certDob);

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1991-01-01', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthWorksForLithuania(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '39005150001', 'LT');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1990-05-15', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthReturnsDateWithZeroTime(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '39005150001', 'EE');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('00:00:00', $dob->format('H:i:s'));
    }

    #[Test]
    public function getGenderReturnsMaleForOddGenderCentury(): void
    {
        // 1 = male (1800s)
        $identity = new AuthenticationIdentity('John', 'Doe', '18501010001', 'EE');
        $this->assertSame('M', $identity->getGender());

        // 3 = male (1900s)
        $identity = new AuthenticationIdentity('John', 'Doe', '39005150001', 'EE');
        $this->assertSame('M', $identity->getGender());

        // 5 = male (2000s)
        $identity = new AuthenticationIdentity('John', 'Doe', '50101010001', 'EE');
        $this->assertSame('M', $identity->getGender());

        // 7 = male (2100s)
        $identity = new AuthenticationIdentity('John', 'Doe', '70101010001', 'EE');
        $this->assertSame('M', $identity->getGender());
    }

    #[Test]
    public function getGenderReturnsFemaleForEvenGenderCentury(): void
    {
        // 2 = female (1800s)
        $identity = new AuthenticationIdentity('Jane', 'Doe', '28501010001', 'EE');
        $this->assertSame('F', $identity->getGender());

        // 4 = female (1900s)
        $identity = new AuthenticationIdentity('Jane', 'Doe', '49005150001', 'EE');
        $this->assertSame('F', $identity->getGender());

        // 6 = female (2000s)
        $identity = new AuthenticationIdentity('Jane', 'Doe', '60101010001', 'EE');
        $this->assertSame('F', $identity->getGender());

        // 8 = female (2100s)
        $identity = new AuthenticationIdentity('Jane', 'Doe', '80101010001', 'EE');
        $this->assertSame('F', $identity->getGender());
    }

    #[Test]
    public function getGenderReturnsNullForNonBalticCountry(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '39005150001', 'FI');

        $this->assertNull($identity->getGender());
    }

    #[Test]
    public function getGenderReturnsNullForEmptyIdentityCode(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '', 'EE');

        $this->assertNull($identity->getGender());
    }

    #[Test]
    public function getGenderReturnsNullForNonDigitFirstChar(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', 'A9005150001', 'EE');

        $this->assertNull($identity->getGender());
    }

    #[Test]
    public function getGenderReturnsNullForGenderCenturyDigit9(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '99005150001', 'EE');

        $this->assertNull($identity->getGender());
    }

    #[Test]
    public function getGenderReturnsNullForGenderCenturyDigit0(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '09005150001', 'EE');

        $this->assertNull($identity->getGender());
    }

    #[Test]
    public function getAgeReturnsNullForNonBalticCountry(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '39005150001', 'FI');

        $this->assertNull($identity->getAge());
    }

    #[Test]
    public function getAgeReturnsPositiveIntegerForValidIdentityCode(): void
    {
        // 1990-05-15; should be at least 30+
        $identity = new AuthenticationIdentity('John', 'Doe', '39005150001', 'EE');

        $age = $identity->getAge();
        $this->assertNotNull($age);
        $this->assertGreaterThanOrEqual(35, $age);
    }

    #[Test]
    public function getDateOfBirthForFemale1800s(): void
    {
        // 2 = female, 1800s; 850101 = 1885-01-01
        $identity = new AuthenticationIdentity('Jane', 'Doe', '28501010001', 'EE');

        $dob = $identity->getDateOfBirth();
        $this->assertNotNull($dob);
        $this->assertSame('1885-01-01', $dob->format('Y-m-d'));
    }

    #[Test]
    public function getDateOfBirthReturnsNullForLatviaInvalidCentury(): void
    {
        // LV format with invalid century indicator (3)
        $identity = new AuthenticationIdentity('John', 'Doe', '150590-30001', 'LV');

        $this->assertNull($identity->getDateOfBirth());
    }

    #[Test]
    public function getDateOfBirthReturnsNullForLatviaShortCode(): void
    {
        $identity = new AuthenticationIdentity('John', 'Doe', '1234', 'LV');

        $this->assertNull($identity->getDateOfBirth());
    }

    /**
     * Belgian number with the check digits for the given century.
     */
    private static function belgianNumber(string $firstNineDigits, bool $bornIn2000OrLater): string
    {
        $number = (int) $firstNineDigits + ($bornIn2000OrLater ? 2000000000 : 0);

        return $firstNineDigits . sprintf('%02d', 97 - $number % 97);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function belgianDateOfBirthProvider(): array
    {
        return [
            'born in 1985, published example' => ['85073003328', '1985-07-30'],
            'born in 1900s' => [self::belgianNumber('900515001', false), '1990-05-15'],
            'born in 2000s' => [self::belgianNumber('010203001', true), '2001-02-03'],
            'same digits, born in 1900s' => [self::belgianNumber('010203001', false), '1901-02-03'],
            'leap day in 2000' => [self::belgianNumber('000229001', true), '2000-02-29'],
            'check digits 97' => ['85010101697', '1985-01-01'],
            'BIS number, month + 20' => [self::belgianNumber('853230001', false), '1985-12-30'],
            'BIS number, month + 40' => [self::belgianNumber('854730001', false), '1985-07-30'],
            'BIS number, month + 40, born in 2000s' => [self::belgianNumber('055230001', true), '2005-12-30'],
        ];
    }

    #[Test]
    #[DataProvider('belgianDateOfBirthProvider')]
    public function getDateOfBirthWorksForBelgium(string $identityCode, string $expected): void
    {
        $identity = new AuthenticationIdentity('Jan', 'Peeters', $identityCode, 'BE');

        $this->assertSame($expected . ' 00:00:00', $identity->getDateOfBirth()?->format('Y-m-d H:i:s'));
        $this->assertNotNull($identity->getAge());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidBelgianNumberProvider(): array
    {
        return [
            'wrong check digits' => ['85073003329'],
            'check digits 00' => ['85010101600'],
            'too short' => ['8507300332'],
            'too long' => ['850730033280'],
            'with separators' => ['85.07.30-033.28'],
            'trailing newline' => ["85073003328\n"],
            'not digits' => ['8507300332A'],
            'empty' => [''],
            'unknown month' => [self::belgianNumber('850030001', false)],
            'month 13' => [self::belgianNumber('851330001', false)],
            'month 20' => [self::belgianNumber('852030001', false)],
            'month 33' => [self::belgianNumber('853330001', false)],
            'month 40' => [self::belgianNumber('854030001', false)],
            'month 53' => [self::belgianNumber('855330001', false)],
            'day 31 in April' => [self::belgianNumber('850431001', false)],
            'unknown day' => [self::belgianNumber('850700001', false)],
            'leap day in 1900' => [self::belgianNumber('000229001', false)],
            'number of an identity card' => ['590082394654'],
        ];
    }

    #[Test]
    #[DataProvider('invalidBelgianNumberProvider')]
    public function getDateOfBirthReturnsNullForInvalidBelgianNumber(string $identityCode): void
    {
        $identity = new AuthenticationIdentity('Jan', 'Peeters', $identityCode, 'BE');

        $this->assertNull($identity->getDateOfBirth());
        $this->assertNull($identity->getAge());
    }

    #[Test]
    public function documentNumberIsNotReadAsPersonalCode(): void
    {
        // Begins like a personal code
        $identity = new AuthenticationIdentity('Jonas', 'Jonaitis', '21012055', 'LT');

        $this->assertNull($identity->getDateOfBirth());
        $this->assertNull($identity->getAge());
        $this->assertNull($identity->getGender());
    }
}
