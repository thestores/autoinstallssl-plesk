<?php

declare(strict_types=1);

/*
 * Stand-ins for the Plesk SDK classes the extension uses, just enough to run its library outside Plesk.
 * Each test sets up the domains, clients and database answers it needs (Fake::reset()).
 */

final class Fake
{
    /** @var array<string,callable> SQL text (start) => function(array $bind): mixed */
    public static array $sql = [];
    /** @var array<int,array{0:string,1:array}> */
    public static array $sbin = [];
    /** @var array<int,array{0:string,1:array}> */
    public static array $cli = [];
    public static string $var = '';

    public static function reset(): void
    {
        self::$sql  = [];
        self::$sbin = [];
        self::$cli  = [];
        self::$var  = sys_get_temp_dir() . '/ais-plesk-test-' . bin2hex(random_bytes(5));
        mkdir(self::$var, 0700, true);
        pm_Domain::$all = [];
    }

    public static function temp(): string
    {
        $dir = sys_get_temp_dir() . '/ais-plesk-test-' . bin2hex(random_bytes(5));
        mkdir($dir, 0755, true);

        return $dir;
    }
}

class pm_Exception extends Exception
{
}

final class pm_Client
{
    /** @param int[] $access domain IDs Plesk lets this user reach (a reseller: also the customers') */
    public function __construct(private int $id, private bool $admin = false, private array $access = [], private string $email = '')
    {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function isAdmin(): bool
    {
        return $this->admin;
    }

    public function hasAccessToDomain(int $id): bool
    {
        return $this->admin || in_array($id, $this->access, true);
    }

    public function getProperty(string $name): string
    {
        return $name === 'email' ? $this->email : '';
    }
}

final class pm_Domain
{
    /** @var pm_Domain[] */
    public static array $all = [];

    public function __construct(
        private int $id,
        private string $name,
        public int $owner,
        private string $root = '',
        private bool $permission = true,
        public ?pm_Dns_Zone $zone = null,
    ) {
        self::$all[] = $this;
    }

    /** @return pm_Domain[] */
    public static function getAllDomains(): array
    {
        return self::$all;
    }

    /** @return pm_Domain[] */
    public static function getDomainsByClient(pm_Client $client): array
    {
        return array_values(array_filter(self::$all, static fn (pm_Domain $d): bool => $d->owner === $client->getId()));
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDocumentRoot(): string
    {
        return $this->root;
    }

    public function hasHosting(): bool
    {
        return $this->root !== '';
    }

    public function hasPermission(string $name): bool
    {
        return $this->permission;
    }

    public function getDnsZone(): pm_Dns_Zone
    {
        if ($this->zone === null) {
            throw new pm_Exception('no zone');
        }

        return $this->zone;
    }
}

final class pm_Dns_Zone
{
    /** @var pm_Dns_Record[] */
    public array $records = [];

    public function __construct(private string $name, private bool $enabled = true)
    {
    }

    public function getName(): string
    {
        return $this->name . '.';
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function isMaster(): bool
    {
        return true;
    }

    /** @return pm_Dns_Record[] */
    public function getRecordsByType(string $type): array
    {
        return array_values(array_filter($this->records, static fn (pm_Dns_Record $r): bool => $r->type === $type));
    }
}

final class pm_Dns_Record
{
    public const TYPE_NS   = 'NS';
    public const TYPE_A    = 'A';
    public const TYPE_AAAA = 'AAAA';

    public ?pm_Dns_Zone $zone = null;
    public string $type = '';
    public string $host = '';
    public string $value = '';

    public static function make(pm_Dns_Zone $zone, string $type, string $host, string $value): self
    {
        $record = (new self())->setZone($zone)->setType($type)->setHost($host)->setValue($value);
        $zone->records[] = $record;

        return $record;
    }

    public function setZone(pm_Dns_Zone $zone): self
    {
        $this->zone = $zone;

        return $this;
    }

    public function setType(string $type): self
    {
        $this->type = $type;

        return $this;
    }

    public function setHost(string $host): self
    {
        $this->host = $host;

        return $this;
    }

    public function setValue(string $value): self
    {
        $this->value = $value;

        return $this;
    }

    public function setTtl(int $ttl): self
    {
        return $this;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function save(): void
    {
        $this->zone->records[] = $this;
    }

    public function remove(): void
    {
        $this->zone->records = array_values(array_filter($this->zone->records, fn (pm_Dns_Record $r): bool => $r !== $this));
    }
}

final class FakeDb
{
    private function answer(string $sql, array $bind): mixed
    {
        foreach (Fake::$sql as $start => $answer) {
            if (str_starts_with($sql, $start)) {
                return $answer($bind, $sql);
            }
        }
        throw new RuntimeException('unexpected SQL: ' . $sql);
    }

    public function fetchAll(string $sql, array $bind = []): array
    {
        return (array)$this->answer($sql, $bind);
    }

    public function fetchCol(string $sql, array $bind = []): array
    {
        return (array)$this->answer($sql, $bind);
    }

    public function fetchPairs(string $sql, array $bind = []): array
    {
        return (array)$this->answer($sql, $bind);
    }

    public function fetchOne(string $sql, array $bind = []): mixed
    {
        return $this->answer($sql, $bind);
    }
}

final class pm_Bootstrap
{
    public static function getDbAdapter(): FakeDb
    {
        return new FakeDb();
    }
}

final class pm_Log
{
    public static function err(string $message): void
    {
    }

    public static function warn(string $message): void
    {
    }
}

final class pm_Context
{
    public static function getVarDir(): string
    {
        return Fake::$var . '/';
    }
}

final class pm_ApiCli
{
    public static function callSbin(string $name, array $args): array
    {
        Fake::$sbin[] = [$name, $args];

        return ['code' => 0];
    }

    public static function call(string $name, array $args): array
    {
        Fake::$cli[] = [$name, $args];

        return ['code' => 0];
    }
}

/** The file manager of one domain: here simply the local file system (the paths are real temporary folders). */
final class pm_FileManager
{
    public function __construct(private int $domainId)
    {
    }

    public function fileExists(string $path): bool
    {
        return file_exists($path);
    }

    public function isDir(string $path): bool
    {
        return is_dir($path);
    }

    public function fileGetContents(string $path): string
    {
        return (string)file_get_contents($path);
    }

    public function filePutContents(string $path, string $content): void
    {
        file_put_contents($path, $content);
    }

    public function mkdir(string $path, string $mode, bool $recursive): void
    {
        mkdir($path, 0755, $recursive);
    }

    public function removeFile(string $path): void
    {
        unlink($path);
    }
}
