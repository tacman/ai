<?php

namespace App\Tests\Documentation;

use App\Documentation\RepositoryMarkdownLoader;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Store\Document\Loader\MarkdownLoader;

final class RepositoryMarkdownLoaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/repository-markdown-loader-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/guide', 0777, true);
        file_put_contents($this->directory.'/index.md', "# Home\n\nWelcome.");
        file_put_contents($this->directory.'/guide/search.md', "# Search\n\nFind things.");
        file_put_contents($this->directory.'/ignored.txt', 'Ignored.');
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/guide/search.md');
        @unlink($this->directory.'/index.md');
        @unlink($this->directory.'/ignored.txt');
        @rmdir($this->directory.'/guide');
        @rmdir($this->directory);
    }

    public function testLoadsMarkdownRecursivelyWithPortableStableSources(): void
    {
        $loader = new RepositoryMarkdownLoader(
            new MarkdownLoader(),
            'https://docs.example.test/latest/',
            'https://git.example.test/docs',
        );

        $first = iterator_to_array($loader->load($this->directory));
        $second = iterator_to_array($loader->load($this->directory));

        self::assertCount(2, $first);
        self::assertSame('guide/search.md', $first[0]->getMetadata()->getSource());
        self::assertSame('index.md', $first[1]->getMetadata()->getSource());
        self::assertSame($first[0]->getId(), $second[0]->getId());
        self::assertSame('https://docs.example.test/latest/guide/search/', $first[0]->getMetadata()['canonical_url']);
        self::assertSame('https://docs.example.test/latest/', $first[1]->getMetadata()['canonical_url']);
        self::assertSame('https://git.example.test/docs', $first[0]->getMetadata()['repository']);
    }
}
