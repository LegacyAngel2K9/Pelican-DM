<?php

declare(strict_types=1);

namespace App\Entities;

use ValueError;

enum SshAuthenticationType: string
{
    case Password = 'password';
    case PrivateKey = 'private_key';
    case PrivateKeyWithPassphrase = 'private_key_passphrase';

    public function label(): string
    {
        return match ($this) {
            self::Password                 => 'Password',
            self::PrivateKey               => 'SSH private key',
            self::PrivateKeyWithPassphrase => 'SSH private key + passphrase',
        };
    }

    public static function fromInput(string $value): self
    {
        try {
            return self::from($value);
        } catch (ValueError) {
            throw new CredentialException('Invalid SSH authentication type.');
        }
    }
}
