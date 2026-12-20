<?php

declare(strict_types=1);

use SslPlugin\Panel\KeyTypes;
use SslPlugin\Panel\LocalCsr;

/**
 * Private keys, kept in Plesk's certificate storage of the website they are for. A key's ID is the ID of its
 * storage entry. Plesk takes no bare key, so a new key is stored together with a request for the same name.
 */
final class Modules_Autoinstallssl_Keys implements \SslPlugin\Panel\Keys
{
    public function __construct(
        private readonly Modules_Autoinstallssl_Repository $repository,
        private readonly Modules_Autoinstallssl_Domains $domains,
        private readonly string $label = 'SSL plugin',
    ) {
    }

    /** @return array{id:string,type:string,created:int} */
    public function newKey(string $type = KeyTypes::DEFAULT, string $forName = ''): array
    {
        if (!in_array($type, KeyTypes::ALL, true)) {
            throw new \InvalidArgumentException('Unsupported key type: ' . $type);
        }
        $domain = $this->domains->domainFor($forName);
        if ($domain === null) {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('This domain is not one of your websites.'));
        }
        $options = match ($type) {
            'rsa-2048'         => ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048],
            'rsa-4096'         => ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 4096],
            'ecdsa-prime256v1' => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'],
            'ecdsa-secp384r1'  => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1'],
        };
        $key = @openssl_pkey_new($options);
        $pem = '';
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('The private key could not be created.'));
        }
        // the request stored next to the key names the website itself; the one sent with the order is built later
        $csr   = LocalCsr::build($pem, strtolower($domain->getName()));
        $name  = substr($this->label . ' ' . strtolower($domain->getName()), 0, 200) . ' ' . gmdate('Y-m-d His') . ' ' . bin2hex(random_bytes(2));
        $entry = $this->repository->create($domain, $name, $pem, $csr);

        return ['id' => (string)$entry['id'], 'type' => $type, 'created' => time()];
    }

    public function keyText(string $keyId): string
    {
        $entry = ctype_digit($keyId) ? $this->repository->entry((int)$keyId) : null;
        if ($entry === null || $entry['key'] === '') {
            throw new Modules_Autoinstallssl_PleskException(Modules_Autoinstallssl_Text::t('The private key is no longer in Plesk.'));
        }

        return $entry['key'];
    }

    public function keyExists(string $keyId): bool
    {
        $entry = ctype_digit($keyId) ? $this->repository->entry((int)$keyId) : null;

        return $entry !== null && $entry['key'] !== '';
    }

    /** @return array{id:string,text:string}|null */
    public function findKeyFor(array $certificates, int $limit = 60): ?array
    {
        $wanted = [];
        foreach ($certificates as $certificate) {
            $public = @openssl_pkey_get_public((string)$certificate);
            $detail = $public === false ? false : openssl_pkey_get_details($public);
            if (is_array($detail) && isset($detail['key'])) {
                $wanted[] = $detail['key'];
            }
        }
        if ($wanted === []) {
            return null;
        }
        // Every entry of the owner is looked at: they all come from one query here, so $limit (meant for panels
        // that fetch keys one by one) would only hide the key of a customer with many certificates.
        foreach ($this->repository->entries() as $entry) {
            $public = self::publicPart($entry['key']);
            if ($public !== '' && in_array($public, $wanted, true)) {
                return ['id' => (string)$entry['id'], 'text' => $entry['key']];
            }
        }

        return null;
    }

    /**
     * Removes the plugin's own entries nothing refers to any more. Plesk itself refuses to remove an entry a
     * website still uses, so an installed certificate can never be taken away here.
     *
     * @return array{keys:string[],csrs:string[]}
     */
    public function cleanup(array $ownKeyIds, array $ownCsrIds, array $keep, array $keepCsrs = []): array
    {
        $removed = [];
        $guarded = [];
        foreach ($this->repository->entries() as $entry) {
            $guarded[(string)$entry['id']] = $entry;
        }
        foreach (array_diff(array_map('strval', $ownKeyIds), array_map('strval', $keep)) as $id) {
            if (!isset($guarded[$id])) {
                $removed[] = $id; // already gone from Plesk: stop tracking it
                continue;
            }
            $domain = $this->domains->domainById($guarded[$id]['domain_id']);
            if ($domain !== null && $this->repository->usedByMail($domain, (int)$id)) {
                continue; // mail was left on this older certificate on purpose: it goes when mail has moved on
            }
            if ($domain !== null && $this->repository->remove($domain, $guarded[$id]['name'])) {
                $removed[] = $id;
            }
        }

        return ['keys' => array_values($removed), 'csrs' => array_values(array_map('strval', $ownCsrIds))];
    }

    public static function publicPart(string $keyPem): string
    {
        $key    = $keyPem === '' ? false : @openssl_pkey_get_private($keyPem);
        $detail = $key === false ? false : openssl_pkey_get_details($key);

        return is_array($detail) ? (string)($detail['key'] ?? '') : '';
    }
}
