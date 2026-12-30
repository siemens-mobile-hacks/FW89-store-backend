<?php

declare(strict_types=1);

namespace Store\Tests;

use Store\Catalog\Search;
use Store\Kernel;
use Symfony\Component\HttpFoundation\Request;

final class CatalogTest extends StoreTestCase
{
    public function testSdkSearchAndScreenSelection(): void
    {
        $dir = "$this->uploads/apps";
        $this->app("$dir/a.pkg89", '1.9', '0.71', "description=First\n");
        $this->app("$dir/b.pkg89", '1.10', '0.90', "sdk-min=0.80\nsdk-max=0.95\n");
        $this->app("$dir/c.pkg89", '2', '0.100', "platforms=sgold\nscreens=132x176,128x160\n");
        self::assertSame([0, 3], $this->publish());
        $index = $this->feed('apps');
        $search = fn ($q) => Search::search($index, $q)['apps'];
        self::assertSame([], $search('sdk=0.9'));
        self::assertSame('1.9', $search('sdk=0.71')[0]['version']);
        $app = $search('sdk=0.85&platform=sgold')[0];
        self::assertSame(['1.10', '2', '0.100'], [$app['version'], $app['newer_version'], $app['newer_sdk']]);
        self::assertSame('2', $search('platform=sgold&screen=128x160')[0]['version']);
        self::assertSame('1.10', $search('platform=sgold&screen=130x130')[0]['version']);
        self::assertSame('1.9', $search('platform=sgold2-132x176&sdk=0.100')[0]['version']);
        self::assertSame([], $search('platform=sgold&q=First'));
        self::assertCount(2, $search(''));
        self::assertCount(1, $search('page=2&limit=1'));
        self::assertSame([], $search('page=3&limit=1'));
    }

    public function testScreenVariantsSurviveSelectedUpdates(): void
    {
        $dir = "$this->uploads/apps/chat";
        foreach (['132x176', '130x130'] as $screen) {
            $path = "$dir/$screen.pkg89";
            $this->app($path, listing: "platforms=sgold\nscreens=$screen\n");
        }
        self::assertSame([0, 2], $this->publish());
        file_put_contents("$dir/130x130.json", '{"description":"Small"}');
        self::assertSame([0, 2], (new \Store\Publishing\Publisher())->publish($this->root, [$path]));
        $index = $this->feed('apps');
        $query = 'name=chat&platform=sgold&screen=';
        self::assertSame('Small', Search::search($index, $query.'130x130')['apps'][0]['description']);
        self::assertSame('', Search::search($index, $query.'132x176')['apps'][0]['description']);
        $missing = Search::search($index, $query.'128x160');
        self::assertSame([], $missing['apps']);
        self::assertCount(2, $missing['targets']);
        self::assertCount(2, Search::search($index, 'name=chat')['apps']);
        self::assertArrayNotHasKey('targets', Search::search($index, ''));
        $this->publish();
        self::assertSame($index, $this->feed('apps'));
    }

    public function testDuplicateBuildWithReorderedTargetsIsRejected(): void
    {
        $dir = "$this->uploads/apps";
        $this->app("$dir/first.pkg89", '1', listing: "screens=132x176,130x130\n");
        $this->app("$dir/other.pkg89", '1.0', listing: "screens=130x130,132x176\n");
        $this->refused('Duplicate app build');
    }

    public function testBlockIntegrityForCatalogPackagesAndCollections(): void
    {
        $file = "$this->uploads/apps/chat.pkg89";
        $data = str_repeat('a', 32768).'b';
        $manifest = "fw89-package=2\nname=chat\nversion=1\nres=data\nlength=32769\n";
        $checks = hash('sha256', substr($data, 0, 32768), true).hash('sha256', 'b', true);
        $valid = ['manifest' => $manifest, 'checksums' => $checks, 'share/data' => $data];
        $this->zip($file, $valid);
        self::assertSame([0, 1], $this->publish());
        $index = $this->feed('apps');
        $this->zip($file, ['manifest' => str_replace('32769', '32768', $manifest)] + $valid);
        $this->refused('Member size mismatch');
        $this->zip($file, $valid + ['extra' => 'data']);
        $this->refused('inventory mismatch');
        $this->zip($file, ['share/data' => $data] + $valid);
        $this->refused('sequential ZIP');
        $bad = $this->zip($file, array_replace($valid, ['share/data' => str_repeat('a', 32769)]));
        $this->refused('Block checksum mismatch');
        $this->zip($file, [
            'manifest' => "fw89-package=2\nname=chat\nversion=1\npkg=inner.pkg89\n",
            'inner.pkg89' => $bad,
        ]);
        $this->refused('Block checksum mismatch');
        self::assertSame($index, $this->feed('apps'));
    }

    public function testCollectionBounds(): void
    {
        $one = $this->app("$this->root/one.pkg89", '1', '0.71', "sdk-max=0.91\n");
        $two = $this->app("$this->root/two.pkg89", '1', '0.104', '', 'a'."\0requires=core>=0.90.0");
        $this->zip("$this->uploads/apps/both.pkg89", [
            'manifest' => "fw89-package=2\nname=both\nversion=1\npkg=one.pkg89\npkg=two.pkg89\n",
            'one.pkg89' => $one,
            'two.pkg89' => $two,
        ]);
        $this->publish();
        $entry = $this->feed('apps')['apps'][0];
        self::assertTrue($entry['collection']);
        self::assertSame(['0.90', '0.91'], [$entry['sdk_min'], $entry['sdk_max']]);
    }

    public function testMetadataTranslationsAndWithdrawal(): void
    {
        $base = "$this->uploads/apps/chat";
        $this->app("$base.pkg89", listing: "icon=3\ndescription=Read\ndescription=\ndescription=Bücher\n");
        $zip = new \ZipArchive();
        self::assertTrue($zip->open("$base.pkg89"));
        $zip->addFromString('catalog.json', '{"icon":30}');
        $zip->close();
        mkdir("$base.screenshots");
        $png = "\x89PNG\r\n\x1a\nexample";
        file_put_contents("$base.screenshots/01.png", $png);
        file_put_contents("$base.json", '{"translations":{"ru":{"title":"Чат","description":"Пример"}}}');
        $this->publish();
        $index = $this->feed('apps');
        $item = $index['apps'][0];
        self::assertSame(30, $item['icon']);
        self::assertSame("Read\n\nBücher", $item['description']);
        self::assertSame($png, file_get_contents($this->public.$item['screenshots'][0]));
        foreach (['q=ПРИМЕР', 'q=BÜCHER', 'name=chat'] as $query) {
            $app = Search::search($index, $query.'&lang=ru')['apps'][0];
            self::assertSame('Чат', $app['title']);
            self::assertArrayNotHasKey('translations', $app);
        }
        foreach (
            [
                '{"platforms":["wrong"]}',
                '{"screens":["bad"]}',
                '{"translations":[]}',
                '{"translations":{"ru":{"name":"x"}}}',
                '{"sdk_min":"0.90","sdk_max":"0.80"}',
                '{"icon":100}',
            ] as $bad
        ) {
            file_put_contents("$base.json", $bad);
            $this->refused();
            self::assertSame($index, $this->feed('apps'));
        }
        unlink("$base.pkg89");
        $this->publish();
        self::assertSame([], $this->feed('apps')['apps']);
        self::assertFileExists($this->public.$item['url']);
    }

    public function testUnreadableLegacyModuleIsRejected(): void
    {
        $this->zip("$this->uploads/apps/demo.pkg89", [
            'manifest' => "fw89-package=2\nname=demo\nversion=1\nelf=a.elf\n",
            'a.elf' => 'data',
        ]);
        $this->refused('Expected ARM ELF32');
    }

    public function testUnsupportedFormat(): void
    {
        $this->zip("$this->uploads/apps/old.pkg89", ['manifest' => "fw89-package=1\n"]);
        $this->refused('unsupported fw89-package');
    }

    public function testHttpContract(): void
    {
        $kernel = new Kernel('test', false);
        $_SERVER['APP_INDEX'] = "$this->public/v1/apps.json";
        $call = fn ($path, $method = 'GET') => $kernel->handle(Request::create($path, $method));
        try {
            self::assertSame(503, $call('/v1/apps')->getStatusCode());
            $this->publish();
            $response = $call('/v1/apps.json');
            self::assertSame(200, $response->getStatusCode());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertSame('', $call('/v1/apps', 'HEAD')->getContent());
            self::assertSame(405, $call('/v1/apps', 'POST')->getStatusCode());
            foreach (
                [
                    'page=0',
                    'limit=51',
                    'limit=x',
                    'sdk=0.x',
                    'screen=bad',
                    'platform=el71',
                    'lang=de',
                    'other=x',
                    'page=1&page=2',
                    'q=%ff',
                ] as $query
            ) {
                self::assertSame(400, $call('/v1/apps?'.$query)->getStatusCode(), $query);
            }
        } finally {
            unset($_SERVER['APP_INDEX']);
            $kernel->shutdown();
        }
    }
}
