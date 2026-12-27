<?php

namespace Tests\Fixtures;

final class SoftwarePasskey
{
    private const SIGNED_IN_BACKED_UP = 0x1D;

    private const WITH_KEY = 0x40;

    private int $signCount = 0;

    public function __construct(private readonly \OpenSSLAsymmetricKey $key, private readonly string $id) {}

    public static function create(): self
    {
        return new self(self::newKey(), random_bytes(32));
    }

    public function withAnotherKey(): self
    {
        return new self(self::newKey(), $this->id);
    }

    /** @param array<string, mixed> $options */
    public function register(array $options, string $origin): array
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];
        $x = str_pad($ec['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $cose = "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20".$x."\x22\x58\x20".$y;
        $data = $this->authenticatorData($options['rp']['id'], self::SIGNED_IN_BACKED_UP | self::WITH_KEY)
            .str_repeat("\0", 16).pack('n', strlen($this->id)).$this->id.$cose;

        return $this->credential([
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options, $origin)),
            'attestationObject' => self::encode("\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58".chr(strlen($data)).$data),
            'transports' => ['internal'],
        ]);
    }

    /** @param array<string, mixed> $options */
    public function login(array $options, string $origin, string $userHandle): array
    {
        $clientData = $this->clientData('webauthn.get', $options, $origin);
        $data = $this->authenticatorData($options['rpId'], self::SIGNED_IN_BACKED_UP);
        openssl_sign($data.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($data),
            'signature' => self::encode($signature),
            'userHandle' => self::encode($userHandle),
        ]);
    }

    /** @param array<string, mixed> $response */
    private function credential(array $response): array
    {
        return ['id' => self::encode($this->id), 'rawId' => self::encode($this->id), 'type' => 'public-key', 'response' => $response];
    }

    private function authenticatorData(string $relyingParty, int $flags): string
    {
        return hash('sha256', $relyingParty, true).chr($flags).pack('N', ++$this->signCount);
    }

    /** @param array<string, mixed> $options */
    private function clientData(string $type, array $options, string $origin): string
    {
        return json_encode(['type' => $type, 'challenge' => $options['challenge'], 'origin' => $origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    private static function newKey(): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
