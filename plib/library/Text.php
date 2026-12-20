<?php

declare(strict_types=1);

use SslPlugin\I18n\Lang;

/**
 * The language of the customer pages and of the mails to a customer. The shared pages bring their own
 * translations (the core's locales folder); the texts only this extension has are in plib/lang/<code>.php,
 * written the same way: the English text is the key. A text without a translation is shown in English.
 * The administrator's and the reseller's overview pages stay in English.
 */
final class Modules_Autoinstallssl_Text
{
    /** @var array<string,string> */
    private static array $own = [];

    /** Switches to a language by a Plesk locale code ("fr-FR"); an unknown one means English. */
    public static function use(string $locale): void
    {
        Lang::use($locale);
        self::$own = [];
        $code      = Lang::code();
        if ($code === Lang::DEFAULT) {
            return;
        }
        $file  = dirname(__DIR__) . '/lang/' . $code . '.php';
        $texts = is_file($file) ? require $file : [];
        if (is_array($texts)) {
            self::$own = array_filter($texts, static fn ($v, $k): bool => is_string($k) && is_string($v) && $v !== '', ARRAY_FILTER_USE_BOTH);
        }
    }

    /** The language of whoever is signed in to Plesk right now. */
    public static function forSession(): void
    {
        try {
            self::use((string)pm_Locale::getCode());
        } catch (Throwable $e) {
            self::use(Lang::DEFAULT);
        }
    }

    /** The language a Plesk user has chosen: for the background run, which has no session. */
    public static function forClient(pm_Client $client): void
    {
        try {
            self::use((string)$client->getProperty('locale'));
        } catch (Throwable $e) {
            self::use(Lang::DEFAULT);
        }
    }

    /**
     * @param array<string,string|int|float> $values the {name} placeholders, filled after translating
     */
    public static function t(string $text, array $values = []): string
    {
        if (!isset(self::$own[$text])) {
            return Lang::t($text, $values);
        }
        $pairs = [];
        foreach ($values as $name => $value) {
            $pairs['{' . $name . '}'] = (string)$value;
        }

        return strtr(self::$own[$text], $pairs);
    }
}
