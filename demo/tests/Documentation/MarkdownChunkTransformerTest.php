<?php

namespace App\Tests\Documentation;

use App\Documentation\MarkdownChunkTransformer;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\TextDocument;

final class MarkdownChunkTransformerTest extends TestCase
{
    public function testPreservesHeadingHierarchyAndSourceMetadata(): void
    {
        $document = new TextDocument('guide', <<<'MARKDOWN'
# User guide

Introduction.

## SearchKit

SearchKit overview.

### Filters

Filter instructions.

## Mailings

Mailing instructions.
MARKDOWN, new Metadata([Metadata::KEY_SOURCE => 'docs/guide.md']));

        $chunks = iterator_to_array((new MarkdownChunkTransformer())->transform([$document]));

        self::assertCount(4, $chunks);
        self::assertSame(['User guide'], $chunks[0]->getMetadata()['heading_path']);
        self::assertSame(['User guide', 'SearchKit'], $chunks[1]->getMetadata()['heading_path']);
        self::assertSame(['User guide', 'SearchKit', 'Filters'], $chunks[2]->getMetadata()['heading_path']);
        self::assertSame(['User guide', 'Mailings'], $chunks[3]->getMetadata()['heading_path']);
        self::assertSame('docs/guide.md', $chunks[2]->getMetadata()->getSource());
        self::assertInstanceOf(TextDocument::class, $chunks[2]);
        self::assertStringStartsWith("User guide > SearchKit > Filters\n\n", $chunks[2]->getContent());
    }

    public function testUsesDeterministicChunkIds(): void
    {
        $document = new TextDocument('stable-source', "# Heading\n\nContent.");
        $transformer = new MarkdownChunkTransformer();

        $first = iterator_to_array($transformer->transform([$document]));
        $second = iterator_to_array($transformer->transform([$document]));

        self::assertSame($first[0]->getId(), $second[0]->getId());
        self::assertSame($first[0]->getMetadata()['content_hash'], $second[0]->getMetadata()['content_hash']);
    }

    public function testSplitsOversizedSectionsWithoutExceedingLimitBeforeBreadcrumb(): void
    {
        $document = new TextDocument('large', "# Heading\n\nFirst paragraph is here.\n\nSecond paragraph is also here.\n\nThird paragraph finishes it.");

        $chunks = iterator_to_array((new MarkdownChunkTransformer(45, false))->transform([$document]));

        self::assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            self::assertInstanceOf(TextDocument::class, $chunk);
            self::assertLessThanOrEqual(45, mb_strlen($chunk->getContent()));
        }
    }

    public function testDoesNotTreatHeadingsInsideCodeFencesAsSections(): void
    {
        $document = new TextDocument('code', <<<'MARKDOWN'
# Commands

```shell
# This is a shell comment
run-command
```

## Next section

Text.
MARKDOWN);

        $chunks = iterator_to_array((new MarkdownChunkTransformer())->transform([$document]));

        self::assertCount(2, $chunks);
        self::assertInstanceOf(TextDocument::class, $chunks[0]);
        self::assertStringContainsString('# This is a shell comment', $chunks[0]->getContent());
        self::assertSame(['Commands', 'Next section'], $chunks[1]->getMetadata()['heading_path']);
    }
}
