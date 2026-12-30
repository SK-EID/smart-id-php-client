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
use phpseclib3\File\X509;

/**
 * Names that a CA certificate allows in the certificates below it (RFC 5280).
 *
 * Names are in the phpseclib format, for example ['dNSName' => 'example.com'].
 *
 * @internal
 */
final class NameConstraints
{
    /**
     * @param list<array<string, mixed>> $permitted
     * @param list<array<string, mixed>> $excluded
     */
    private function __construct(
        private readonly array $permitted,
        private readonly array $excluded,
    ) {
    }

    /**
     * @param mixed $value Extension value as read by phpseclib
     * @return self|null Null when the extension is not supported
     */
    public static function fromExtension(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }

        $constraints = [];
        foreach (['permittedSubtrees', 'excludedSubtrees'] as $kind) {
            $constraints[$kind] = [];
            foreach ($value[$kind] ?? [] as $subtree) {
                if (
                    !is_array($subtree['base'] ?? null)
                    || (string) ($subtree['minimum'] ?? '0') !== '0'
                    || isset($subtree['maximum'])
                ) {
                    return null;
                }

                $constraints[$kind][] = $subtree['base'];
            }
        }

        // An empty extension is not valid
        return array_filter($constraints) === [] ? null : new self(...array_values($constraints));
    }

    /**
     * Check that none of the names is excluded and that each is permitted.
     *
     * @param array<string, mixed> $subject Distinguished name as read by phpseclib
     * @param mixed $subjectAltName Alternative names as read by phpseclib, an empty array when there are none
     */
    public function allow(array $subject, mixed $subjectAltName): bool
    {
        if (!is_array($subjectAltName)) {
            return false;
        }

        foreach ($this->collectNames($subject, $subjectAltName) as $name) {
            if (!is_array($name) || !$this->allowName((string) key($name), current($name))) {
                return false;
            }
        }

        return true;
    }

    private function allowName(string $type, mixed $name): bool
    {
        foreach (array_column($this->excluded, $type) as $constraint) {
            // A name that cannot be compared is not allowed
            if (
                $this->isWithin($type, $name, $constraint) !== false
                || ($type === 'dNSName' && $this->isWildcardFor((string) $name, $constraint))
            ) {
                return false;
            }
        }

        $permitted = array_column($this->permitted, $type);
        foreach ($permitted as $constraint) {
            if ($this->isWithin($type, $name, $constraint) === true) {
                return true;
            }
        }

        return $permitted === [];
    }

    /**
     * Collect all names of a certificate.
     *
     * @param array<string, mixed> $subject
     * @param array<mixed> $subjectAltName
     * @return list<mixed>
     */
    private function collectNames(array $subject, array $subjectAltName): array
    {
        $names = array_values($subjectAltName);
        if ($subject['rdnSequence'] !== []) {
            $names[] = ['directoryName' => $subject];
        }

        if ($subjectAltName === []) {
            foreach ($this->readAttribute($subject, 'pkcs-9-at-emailAddress') as $email) {
                $names[] = ['rfc822Name' => $email];
            }
        }

        // The common name can also be a host name or an IP address
        $commonNames = $this->readAttribute($subject, 'id-at-commonName');
        if ($commonNames === []) {
            return $names;
        }

        $commonName = end($commonNames);
        if (filter_var($commonName, FILTER_VALIDATE_IP) !== false) {
            $type = 'iPAddress';
        } elseif (
            // Treat an unreadable name as a host name
            $commonName === null
            || filter_var(str_replace('*', 'z', $commonName), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
        ) {
            $type = 'dNSName';
        } else {
            return $names;
        }

        if (array_column($subjectAltName, $type) === []) {
            $names[] = [$type => $commonName];
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $subject
     * @param string $type Attribute type as named by phpseclib
     * @return list<string|null> Values in UTF-8, null for an unreadable one
     */
    private function readAttribute(array $subject, string $type): array
    {
        $values = [];
        foreach (array_merge(...$subject['rdnSequence']) as $attribute) {
            if ($attribute['type'] === $type) {
                $values[] = $this->toUtf8($attribute['value']);
            }
        }

        return $values;
    }

    /**
     * @param mixed $value String with its type as the key, for example ['utf8String' => 'value']
     */
    private function toUtf8(mixed $value): ?string
    {
        $type = is_array($value) ? array_search(key($value), ASN1::ANY_MAP, true) : false;
        $converted = $type === false ? false : ASN1::convert(current($value), $type);

        return $converted === false ? null : $converted;
    }

    /**
     * @return bool|null Null when the name cannot be compared
     */
    private function isWithin(string $type, mixed $name, mixed $constraint): ?bool
    {
        if ($type === 'directoryName') {
            return is_array($name) && is_array($constraint)
                ? $this->isWithinDirectory($name, $constraint)
                : null;
        }

        if ($type === 'iPAddress') {
            return is_string($name) && is_array($constraint)
                ? $this->isWithinSubnet($name, $constraint)
                : null;
        }

        if (!is_string($name) || !is_string($constraint)) {
            return null;
        }

        $name = strtolower($name);
        $constraint = strtolower($constraint);

        return match ($type) {
            'dNSName' => $this->isWithinDomain($name, $constraint),
            'rfc822Name' => $this->isWithinMailDomain($name, $constraint),
            'uniformResourceIdentifier' => $this->hasHostWithin($name, $constraint),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $name
     * @param array<string, mixed> $constraint
     */
    private function isWithinDirectory(array $name, array $constraint): bool
    {
        // A parent name is always a prefix in the canonical form
        return str_starts_with(
            (string) (new X509())->getDN(X509::DN_CANON, $name),
            (string) (new X509())->getDN(X509::DN_CANON, $constraint),
        );
    }

    /**
     * @param array<mixed> $constraint Address and mask
     */
    private function isWithinSubnet(string $name, array $constraint): ?bool
    {
        [$address, $mask] = $constraint + [null, null];
        if (!is_string($address) || !is_string($mask)) {
            return null;
        }

        $name = (string) inet_pton($name);
        $address = (string) inet_pton($address);
        $mask = (string) inet_pton($mask);

        return strlen($name) === strlen($address) && ($name & $mask) === ($address & $mask);
    }

    private function isWithinDomain(string $name, string $constraint): bool
    {
        return $constraint === ''
            || $name === $constraint
            || str_ends_with($name, '.' . ltrim($constraint, '.'));
    }

    private function isWildcardFor(string $name, mixed $host): bool
    {
        $pattern = str_replace('\*', '[^.]*', preg_quote($name, '/'));

        return str_contains($name, '*') && is_string($host) && preg_match("/^{$pattern}$/iD", $host) === 1;
    }

    /**
     * The constraint is a mailbox, a host, or a domain when it begins with a dot.
     */
    private function isWithinMailDomain(string $name, string $constraint): bool
    {
        if (str_contains($constraint, '@')) {
            return $name === $constraint;
        }

        return str_ends_with($name, str_starts_with($constraint, '.') ? $constraint : '@' . $constraint);
    }

    /**
     * The constraint is a host, or a domain when it begins with a dot.
     */
    private function hasHostWithin(string $uri, string $constraint): ?bool
    {
        $host = parse_url($uri, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return str_starts_with($constraint, '.') ? str_ends_with($host, $constraint) : $host === $constraint;
    }
}
