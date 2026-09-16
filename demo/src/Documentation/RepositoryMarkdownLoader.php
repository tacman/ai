<?php

namespace App\Documentation;

use Symfony\AI\Store\Document\Loader\MarkdownLoader;
use Symfony\AI\Store\Document\LoaderInterface;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\TextDocument;
use Symfony\AI\Store\Exception\InvalidArgumentException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Uid\Uuid;

/** Loads every Markdown file in a repository using portable, deterministic source identifiers. */
final class RepositoryMarkdownLoader implements LoaderInterface
{
    public function __construct(
        private readonly MarkdownLoader $markdownLoader,
        private readonly ?string $canonicalBaseUrl = null,
        private readonly ?string $repository = null,
    ) {
    }

    public function load(?string $source = null, array $options = []): iterable
    {
        if (null === $source || !is_dir($source)) {
            throw new InvalidArgumentException(sprintf('RepositoryMarkdownLoader requires an existing directory as source, "%s" given.', $source ?? 'null'));
        }

        $root = realpath($source);
        if (false === $root) {
            throw new InvalidArgumentException(sprintf('Unable to resolve documentation directory "%s".', $source));
        }

        $files = (new Finder())
            ->files()
            ->name('*.md')
            ->in($root)
            ->sortByName();

        $namespace = Uuid::fromString('6ba7b811-9dad-11d1-80b4-00c04fd430c8');
        foreach ($files as $file) {
            $relativePath = str_replace('\\', '/', $file->getRelativePathname());
            foreach ($this->markdownLoader->load($file->getRealPath(), $options) as $document) {
                if (!$document instanceof TextDocument) {
                    continue;
                }

                $metadata = new Metadata([
                    ...$document->getMetadata(),
                    Metadata::KEY_SOURCE => $relativePath,
                    'source_path' => $relativePath,
                    'canonical_url' => $this->canonicalUrl($relativePath),
                    'repository' => $this->repository,
                ]);

                yield new TextDocument(
                    Uuid::v5($namespace, $relativePath)->toRfc4122(),
                    $document->getContent(),
                    $metadata,
                );
            }
        }
    }

    private function canonicalUrl(string $relativePath): ?string
    {
        if (null === $this->canonicalBaseUrl || '' === trim($this->canonicalBaseUrl)) {
            return null;
        }

        $publishedPath = preg_replace('/(?:^|\/)index\.md$/', '', $relativePath);
        $publishedPath = preg_replace('/\.md$/', '/', $publishedPath ?? $relativePath);

        return rtrim($this->canonicalBaseUrl, '/').'/'.ltrim($publishedPath ?? '', '/');
    }
}
