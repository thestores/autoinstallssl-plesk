<?php

declare(strict_types=1);

/**
 * Dev only (never in a release package): turns one of this extension's installed certificates into what the
 * earlier version (3.x) would have left behind, to try the migration without a working 3.x.
 *   plesk bin extension --exec autoinstallssl dev-make-3x-row.php LOGIN RECORD [busy|notoken|gone|wrongorder]
 * The record is taken off the customer's list (the certificate stays installed in Plesk) and a row with its
 * token is written into 3.x's table. The token is never printed.
 */
pm_Context::init('autoinstallssl');
Modules_Autoinstallssl_Core::boot();

$client = pm_Client::getByLogin((string)($argv[1] ?? ''));
$id     = (string)($argv[2] ?? '');
$kind   = (string)($argv[3] ?? '');
$store  = new \SslPlugin\Store\AccountStore(Modules_Autoinstallssl_Core::ownerFolder((int)$client->getId()), \SslPlugin\Store\ServerId::current());
$record = $store->read()->get($id);
if ($record === null || $record->vendor !== 'tss') {
    fwrite(STDERR, "No such TheSSLStore record.\n");
    exit(1);
}
$raw = base64_decode(strtr($record->token, '-_', '+/') . '==', true);
$db  = pm_Bootstrap::getDbAdapter();
$db->insert('tss_autoinstall_subscription', [
    'store_order_id'           => $kind === 'wrongorder' ? 1 : (int)$record->orderRef,
    'vendor_order_id'          => 0,
    'vendor_name'              => 'dev',
    'domain_name'              => $kind === 'gone' ? 'gone.example.test' : (string)($record->names[0] ?? ''),
    'token'                    => $kind === 'notoken' ? '' : $raw,
    'posted_additional_domain' => '[]',
    'product_type'             => 'dev',
    'created_date'             => gmdate('Y-m-d'),
    'cert_expiry_date'         => gmdate('Y-m-d', (int)($record->installed['not_after'] ?? time() + 86400 * 90)),
    'order_expiry_date'        => gmdate('Y-m-d', $record->orderEndsAt > 0 ? $record->orderEndsAt : time() + 86400 * 300),
    'order_reissue_date'       => gmdate('Y-m-d', time() + 86400 * 60),
    'is_active'                => $kind === 'busy' ? '0' : '1',
    'status'                   => $kind === 'busy' ? '1' : '0',
]);
$row = (int)$db->lastInsertId();
if ($kind === '') {
    $store->update(static fn (\SslPlugin\Store\StoreData $data) => $data->remove($id));
}
echo 'row ', $row, ' for ', (string)($record->names[0] ?? ''), ', order ', $record->orderRef, $kind === '' ? ', record removed from the list' : ' (' . $kind . ', record kept)', "\n";
