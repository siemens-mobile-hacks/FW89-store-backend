<?php

declare(strict_types=1);

namespace Store\Publishing;

use Devium\Toml\Toml;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

final class Website
{
    public const PAGES = ['index', 'firmware', 'apps', 'app', 'install', 'logs', '404'];
    private const SOURCE = __DIR__.'/../../website';

    public static function strings(string $language): array
    {
        $table = Toml::decode(file_get_contents(self::SOURCE.'/strings.toml'), asArray: true);
        $texts = [];
        foreach ($table as $section => $entries) {
            foreach ($entries as $key => $pair) {
                if (
                    !is_array($pair)
                    || count($pair) !== 2
                    || !is_string($pair['en'] ?? null)
                    || !is_string($pair['ru'] ?? null)
                ) {
                    throw new \RuntimeException("Missing translation $section.$key");
                }
                $texts["$section.$key"] = $pair[$language];
            }
        }

        return $texts;
    }

    private static function render(string $template, array $values): string
    {
        return preg_replace_callback(
            '/\{\{\s*([a-z0-9_.]+)\s*\}\}/',
            fn ($m) => $values[$m[1]] ?? throw new \RuntimeException("Missing text $m[1]"),
            $template,
        );
    }

    public static function build(string $out): void
    {
        $source = self::SOURCE;
        $fs = new Filesystem();
        $fs->mirror("$source/static", "$out/static");
        $hash = hash_init('sha256');
        foreach (
            Finder::create()
                ->files()
                ->in("$out/static")
                ->sortByName() as $file
        ) {
            hash_update_file($hash, $file->getPathname());
        }
        $version = substr(hash_final($hash), 0, 12);
        $layout = file_get_contents("$source/layout.html");
        $phones = json_decode(file_get_contents("$source/phones.json"), flags: JSON_THROW_ON_ERROR);
        foreach (['en' => '', 'ru' => '/ru'] as $lang => $root) {
            $texts = self::strings($lang);
            $text = [];
            foreach ($texts as $key => $value) {
                if (str_starts_with($key, 'js.')) {
                    $text[substr($key, 3)] = $value;
                }
            }
            $fs->mkdir($out.$root);
            foreach (self::PAGES as $page) {
                $path = $page === 'index' ? '' : $page;
                $data = json_encode(
                    compact('lang', 'root', 'page', 'text', 'phones'),
                    JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                );
                $values = $texts +
                    compact('lang', 'root', 'page', 'version', 'data') + [
                        'title' => $texts["title.$page"],
                        'about' => $texts["about.$page"],
                        'url_en' => "/$path",
                        'url_ru' => "/ru/$path",
                    ];
                foreach (['firmware', 'apps', 'install', 'logs'] as $name) {
                    $values["here.$name"] =
                        $page === $name || ($page === 'app' && $name === 'apps') ? ' aria-current="page"' : '';
                }
                foreach (['en', 'ru'] as $name) {
                    $values["is.$name"] = $name === $lang ? ' aria-current="true"' : '';
                }
                $values['body'] = self::render(file_get_contents("$source/pages/$page.html"), $values);
                file_put_contents("$out$root/$page.html", self::render($layout, $values));
            }
        }
    }
}
