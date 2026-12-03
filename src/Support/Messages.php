<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Translation\Translator;

/**
 * Resolves the package's messages through Laravel's translator (`uploader::messages.*`),
 * in the locale active when the message is built.
 *
 * Without a translator, such as an option object built outside an application,
 * the English text is used.
 *
 * @internal
 */
final class Messages
{
    /**
     * @param  array<string, string|int|float>  $replace
     */
    public static function get(string $key, array $replace = []): string
    {
        $replace = array_map(fn ($value): string => (string) $value, $replace);
        $id = 'uploader::messages.'.$key;
        $container = Container::getInstance();

        if ($container->bound('translator')) {
            $translator = $container->make('translator');

            if ($translator instanceof Translator) {
                $line = $translator->get($id, $replace);

                if (is_string($line) && $line !== $id) {
                    return $line;
                }
            }
        }

        $english = require __DIR__.'/../../resources/lang/en/messages.php';
        $line = is_array($english) && is_string($english[$key] ?? null) ? $english[$key] : $key;

        uksort($replace, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($replace as $name => $value) {
            $line = str_replace(':'.$name, $value, $line);
        }

        return $line;
    }
}
