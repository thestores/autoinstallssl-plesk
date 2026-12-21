<?php

declare(strict_types=1);

use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/** Two customers and the administrator; customer 2's second website has the extension switched off in its plan. */
$world = static function (): array {
    new pm_Domain(10, 'a.tld', 2, '/var/www/vhosts/a.tld/httpdocs');
    new pm_Domain(11, 'b.tld', 2, '/var/www/vhosts/b.tld/httpdocs', false);
    new pm_Domain(20, 'c.tld', 3, '/var/www/vhosts/c.tld/httpdocs');
    new pm_Domain(1, 'admin.tld', 1, '/var/www/vhosts/admin.tld/httpdocs');
    Fake::$sql = ['SELECT dom_id, name FROM domain_aliases' => static fn (): array => [], 'SELECT d.id FROM domains d' => static fn (): array => []];

    return [new pm_Client(1, true), new pm_Client(2, false, [10, 11]), new pm_Client(3, false, [20])];
};
$list = static function (array $names, array $installed = []): StoreData {
    $data = new StoreData('server');
    $one  = Record::create();
    $one->names = $names;
    $one->installed = $installed === [] ? null : ['names' => $installed];
    $data->put($one);

    return $data;
};

return [
    'a customer gets their own websites only, and the plan switch counts on the pages' => static function () use ($world): void {
        [, $two] = $world();
        same([10], array_keys((new Modules_Autoinstallssl_Guard($two))->domains()), 'page');
        same([10, 11], array_keys((new Modules_Autoinstallssl_Guard($two, false))->domains()), 'background job');
        throws(pm_Exception::class, static fn () => (new Modules_Autoinstallssl_Guard($two))->domain(20), 'another customer\'s website');
        throws(pm_Exception::class, static fn () => (new Modules_Autoinstallssl_Guard($two))->domain(11), 'switched off in the plan');
        same('a.tld', (new Modules_Autoinstallssl_Guard($two))->domain(10)->getName());
    },
    'the same message for a website of somebody else and one that does not exist' => static function () use ($world): void {
        [, $two] = $world();
        $guard = new Modules_Autoinstallssl_Guard($two);
        same(throws(pm_Exception::class, static fn () => $guard->domain(20))->getMessage(), throws(pm_Exception::class, static fn () => $guard->domain(999))->getMessage());
    },
    'the administrator\'s own list: own websites plus those its certificates were made for, on the page AND in the job' => static function () use ($world, $list): void {
        [$admin] = $world();
        $ids = static function (Modules_Autoinstallssl_Guard $guard): array {
            $keys = array_keys($guard->domains());
            sort($keys);

            return $keys;
        };
        same([1, 10, 11, 20], $ids(new Modules_Autoinstallssl_Guard($admin, false)), 'the plain guard sees everything');
        $kept = $list(['www.c.tld'], ['a.tld']);
        same(['www.c.tld', 'a.tld'], Modules_Autoinstallssl_Guard::kept($kept));
        $own = Modules_Autoinstallssl_Guard::forOwner($admin, $kept, false);
        same([1, 10, 20], $ids($own), 'admin\'s list in the job');
        same([1, 10, 20], $ids(Modules_Autoinstallssl_Guard::forAdminsOwnList($admin, Modules_Autoinstallssl_Guard::kept($kept))), 'the same on the page');
        same([1], $ids(Modules_Autoinstallssl_Guard::forOwner($admin, new StoreData('server'), false)), 'an empty list: own websites only');
    },
    'a customer\'s job guard ignores the plan switch, the page guard does not' => static function () use ($world, $list): void {
        [, $two] = $world();
        same([10, 11], array_keys(Modules_Autoinstallssl_Guard::forOwner($two, $list([]), false)->domains()));
        same([10], array_keys(Modules_Autoinstallssl_Guard::forOwner($two, $list([]), true)->domains()));
    },
];
