<?php

declare(strict_types=1);

$setup = static function (array &$asked): Modules_Autoinstallssl_Repository {
    new pm_Domain(10, 'a.tld', 2, '/w/a');
    new pm_Domain(11, 'b.tld', 2, '/w/b');
    new pm_Domain(20, 'c.tld', 3, '/w/c');
    Fake::$sql = [
        'SELECT c.id, c.name' => static function (array $bind, string $sql) use (&$asked): array {
            $asked[] = $sql;
            preg_match('/d\.id IN \(([0-9,]+)\)/', $sql, $in);
            preg_match('/c\.id = (\d+)/', $sql, $one);
            $rows = [
                ['id' => 5, 'name' => 'e5', 'pvt_key' => 'k5', 'csr' => '', 'cert' => 'c5', 'ca_cert' => '', 'domain_id' => 10],
                ['id' => 6, 'name' => 'e6', 'pvt_key' => 'k6', 'csr' => '', 'cert' => '', 'ca_cert' => '', 'domain_id' => 11],
                ['id' => 9, 'name' => 'e9', 'pvt_key' => 'k9', 'csr' => '', 'cert' => 'c9', 'ca_cert' => '', 'domain_id' => 20],
            ];

            return array_values(array_filter($rows, static fn (array $r): bool => in_array((string)$r['domain_id'], explode(',', $in[1]), true) && (!isset($one[1]) || (int)$one[1] === $r['id'])));
        },
        'SELECT certificate_id FROM hosting' => static fn (array $bind): int => [10 => 5, 11 => 9][$bind[0]] ?? 0,
    ];

    return new Modules_Autoinstallssl_Repository(new Modules_Autoinstallssl_Guard(new pm_Client(2, false, [10, 11]), false));
};

return [
    'one entry is read by its ID among the owner\'s domains only, not the whole storage' => static function () use ($setup): void {
        $asked = [];
        $repo  = $setup($asked);
        same('k5', $repo->entry(5)['key']);
        same(null, $repo->entry(9), 'another customer\'s entry');
        same(null, $repo->entry(0));
        check(str_contains($asked[0], 'd.id IN (10,11)') && str_contains($asked[0], 'c.id = 5'), 'one row asked for: ' . $asked[0]);
        same([5, 6], array_column($repo->entries(), 'id'), 'every entry of the owner (the fake keeps its own order)');
        same([6], array_column($repo->entries(11), 'id'));
        same([], $repo->entries(20), 'another customer\'s domain');
    },
    'the entry a website uses, only when it is in that website\'s own storage' => static function () use ($setup): void {
        $asked = [];
        $repo  = $setup($asked);
        same(5, $repo->bound(pm_Domain::$all[0])['id']);
        same(null, $repo->bound(pm_Domain::$all[1]), 'bound to an entry of another domain');
        same(null, $repo->bound(pm_Domain::$all[2]), 'not the owner\'s website');
    },
];
