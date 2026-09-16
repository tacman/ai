<?php

namespace App\Documentation;

use Ecourty\TextChunker\Strategy\FixedSizeChunkingStrategy;
use Ecourty\TextChunker\Strategy\MarkdownChunkingStrategy;
use Ecourty\TextChunker\Strategy\ParagraphChunkingStrategy;
use Ecourty\TextChunker\Strategy\SentenceChunkingStrategy;
use Ecourty\TextChunker\TextChunker;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\TextDocument;
use Symfony\AI\Store\Document\TransformerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Splits Markdown on its structure, retaining the complete heading path on every chunk.
 *
 * Oversized sections fall back to paragraphs, sentences, and finally fixed-size chunks.
 * Chunk IDs are deterministic so unchanged repository content can be re-indexed safely.
 */
final class MarkdownChunkTransformer implements TransformerInterface
{
    public const OPTION_MAX_CHUNK_SIZE = 'max_chunk_size';
    public const OPTION_PREPEND_HEADING_PATH = 'prepend_heading_path';

    public function __construct(
        private readonly int $maxChunkSize = 4000,
        private readonly bool $prependHeadingPath = true,
    ) {
        if ($this->maxChunkSize < 1) {
            throw new \InvalidArgumentException('Maximum chunk size must be greater than zero.');
        }
    }

    public function transform(iterable $documents, array $options = []): iterable
    {
        $maxChunkSize = $options[self::OPTION_MAX_CHUNK_SIZE] ?? $this->maxChunkSize;
        $prependHeadingPath = $options[self::OPTION_PREPEND_HEADING_PATH] ?? $this->prependHeadingPath;

        if (!\is_int($maxChunkSize) || $maxChunkSize < 1) {
            throw new \InvalidArgumentException('The "max_chunk_size" option must be a positive integer.');
        }

        foreach ($documents as $document) {
            if (!$document instanceof TextDocument) {
                yield $document;

                continue;
            }

            $headingPath = [];
            $chunkIndex = 0;
            $markdown = self::protectFencedCodeHeadings($document->getContent());
            $sections = (new TextChunker())
                ->setText($markdown)
                ->chunk(new MarkdownChunkingStrategy());

            foreach ($sections as $section) {
                $sectionText = self::restoreFencedCodeHeadings($section->getText());
                $sectionMetadata = $section->getMetadata();
                $headingLevel = $sectionMetadata['heading_level'] ?? null;
                $heading = $sectionMetadata['heading_text'] ?? null;

                if (\is_int($headingLevel) && \is_string($heading)) {
                    $headingPath = \array_slice($headingPath, 0, $headingLevel - 1);
                    $headingPath[$headingLevel - 1] = $heading;
                    $headingPath = \array_values($headingPath);
                }

                foreach ($this->splitOversizedSection($sectionText, $maxChunkSize) as $part) {
                    $content = $part;
                    if ($prependHeadingPath && [] !== $headingPath) {
                        $breadcrumb = implode(' > ', $headingPath);
                        if (!str_starts_with($part, $breadcrumb."\n\n")) {
                            $content = $breadcrumb."\n\n".$part;
                        }
                    }

                    $metadata = new Metadata([
                        ...$document->getMetadata(),
                        Metadata::KEY_PARENT_ID => $document->getId(),
                        Metadata::KEY_TEXT => $content,
                        'heading' => $heading,
                        'heading_level' => $headingLevel,
                        'heading_path' => $headingPath,
                        'chunk_index' => $chunkIndex,
                        'content_hash' => hash('sha256', $content),
                    ]);
                    $namespace = Uuid::fromString('6ba7b811-9dad-11d1-80b4-00c04fd430c8');
                    $source = $document->getMetadata()->getSource() ?? (string) $document->getId();
                    $id = Uuid::v5($namespace, $source.'|'.$chunkIndex)->toRfc4122();

                    yield new TextDocument($id, $content, $metadata);
                    ++$chunkIndex;
                }
            }
        }
    }

    /** @return iterable<string> */
    private function splitOversizedSection(string $text, int $maxChunkSize): iterable
    {
        if (mb_strlen($text) <= $maxChunkSize) {
            yield $text;

            return;
        }

        $units = [];
        $paragraphs = (new TextChunker())->setText($text)->chunk(new ParagraphChunkingStrategy());
        foreach ($paragraphs as $paragraph) {
            $paragraphText = $paragraph->getText();
            if (mb_strlen($paragraphText) <= $maxChunkSize) {
                $units[] = $paragraphText;

                continue;
            }

            $sentences = (new TextChunker())->setText($paragraphText)->chunk(new SentenceChunkingStrategy());
            foreach ($sentences as $sentence) {
                $sentenceText = $sentence->getText();
                if (mb_strlen($sentenceText) <= $maxChunkSize) {
                    $units[] = $sentenceText;

                    continue;
                }

                $fixedChunks = (new TextChunker())->setText($sentenceText)->chunk(new FixedSizeChunkingStrategy($maxChunkSize));
                foreach ($fixedChunks as $fixedChunk) {
                    $units[] = $fixedChunk->getText();
                }
            }
        }

        $buffer = '';
        foreach ($units as $unit) {
            $candidate = '' === $buffer ? $unit : $buffer."\n\n".$unit;
            if ('' !== $buffer && mb_strlen($candidate) > $maxChunkSize) {
                yield $buffer;
                $buffer = $unit;

                continue;
            }

            $buffer = $candidate;
        }

        if ('' !== $buffer) {
            yield $buffer;
        }
    }

    private static function protectFencedCodeHeadings(string $markdown): string
    {
        $inFence = false;
        $lines = preg_split('/\R/', $markdown);
        if (false === $lines) {
            return $markdown;
        }

        foreach ($lines as &$line) {
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                $inFence = !$inFence;
                continue;
            }

            if ($inFence && str_starts_with($line, '#')) {
                $line = "\u{E000}".substr($line, 1);
            }
        }

        return implode("\n", $lines);
    }

    private static function restoreFencedCodeHeadings(string $markdown): string
    {
        return str_replace("\u{E000}", '#', $markdown);
    }
}
