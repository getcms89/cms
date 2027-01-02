<?php

declare(strict_types=1);

namespace Cms89\Cms\Blog\Infrastructure\History;

use Cms89\Cms\Blog\Application\EditPosts;
use Cms89\Cms\Blog\Contracts\EditConflict;
use Cms89\Cms\Blog\Contracts\EditorPost;
use Cms89\Cms\Blog\Contracts\PostMissing;
use Cms89\Cms\Blog\Contracts\SeriesCatalog;
use Cms89\Cms\Blog\Contracts\TaxonomyCatalog;
use Cms89\Cms\Blog\Domain\Series;
use Cms89\Cms\Blog\Domain\TaxonomyTerm;
use Cms89\Cms\History\Contracts\RevisionConflict;
use Cms89\Cms\History\Contracts\RevisionContentMissing;
use Cms89\Cms\History\Contracts\RevisionDocument;
use Cms89\Cms\History\Contracts\RevisionRestorePreview;
use Cms89\Cms\History\Contracts\RevisionSource;
use Cms89\Cms\Shared\Error\UserFacingError;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AutoconfigureTag('app.revision_source')]
final readonly class PostRevisionSource implements RevisionSource, RevisionRestorePreview
{
    public function __construct(
        private EditPosts $editor,
        private EntityManagerInterface $em,
        private UrlGeneratorInterface $urls,
        private TaxonomyCatalog $taxonomy,
        private ?SeriesCatalog $series = null,
    ) {
    }

    public function name(): string
    {
        return 'post';
    }

    public function current(string $id): RevisionDocument
    {
        try {
            return $this->document($this->editor->get($id));
        } catch (PostMissing) {
            throw new RevisionContentMissing();
        }
    }

    public function previewRestore(RevisionDocument $current, array $snapshot): array
    {
        try {
            $snapshot['document'] = $this->editor->validateDocument($snapshot['document']);
        } catch (UserFacingError) {
            // Obsolete blocks remain reviewable. The editor still validates on save.
        }

        return $snapshot;
    }

    public function restorePreviewed(RevisionDocument $current, array $snapshot): RevisionDocument
    {
        $expected = $current->assignmentLabels($snapshot);

        return $this->save($current, $snapshot, function (array $publishedTopics) use ($expected): void {
            // Scalar locking reads bypass entities cached while binding the restore form.
            // Match the repository's lock order and modes, avoiding shared-to-exclusive upgrades.
            foreach (['series', 'topics'] as $group) {
                $assignments = $expected[$group] ?? [];
                if ([] === $assignments) {
                    continue;
                }
                $topics = 'topics' === $group;
                $ids = array_keys($assignments);
                // Reference replacement also locks live topics. Acquire the entire set in ID order.
                if ($topics) {
                    $ids = array_values(array_unique([...$ids, ...$publishedTopics]));
                }
                $query = $this->em->createQueryBuilder()
                    ->select('a.id', $topics ? 'a.name, a.type' : 'a.title', 'a.slug')
                    ->from($topics ? TaxonomyTerm::class : Series::class, 'a')
                    ->where('a.id IN (:ids)')->orderBy('a.id')
                    ->setParameter('ids', $ids)->getQuery();
                $query->setLockMode($topics ? LockMode::PESSIMISTIC_WRITE : LockMode::PESSIMISTIC_READ);
                $rows = array_column($query->getScalarResult(), null, 'id');
                foreach ($assignments as $id => $pair) {
                    $row = $rows[$id] ?? null;
                    $label = null === $row ? null : ($topics ? ucfirst($row['type']).': '.$row['name'] : $row['title']);
                    if ([$label, $row['slug'] ?? null] !== $pair) {
                        throw new RevisionConflict(RevisionConflict::PREVIEW_CHANGED);
                    }
                }
            }
        });
    }

    public function restore(string $id, int $version, array $snapshot): RevisionDocument
    {
        $current = $this->current($id);
        if ($current->version !== $version) {
            throw new RevisionConflict();
        }

        return $this->save($current, $snapshot);
    }

    /** @param array<string, mixed> $snapshot */
    private function save(RevisionDocument $current, array $snapshot, ?\Closure $checkAssignments = null): RevisionDocument
    {
        try {
            $item = $this->editor->save(
                $current->id, $current->version, $snapshot['title'], $snapshot['slug'], $snapshot['document'],
                showTitle: $snapshot['showTitle'] ?? true,
                showDate: $snapshot['showDate'] ?? true,
                excerpt: $snapshot['excerpt'] ?? '',
                featuredImage: $snapshot['featuredImage'] ?? null,
                taxonomyIds: $snapshot['taxonomyIds'] ?? [],
                seo: $snapshot['seo'] ?? [],
                reading: $snapshot['reading'] ?? [],
                checkAssignments: $checkAssignments,
            );
        } catch (RetryableException|DriverException $error) {
            if (!$error instanceof RetryableException && '55P03' !== $error->getSQLState()) {
                throw $error;
            }

            throw new RevisionConflict('The database is busy. Please try restoring again.');
        } catch (EditConflict) {
            throw new RevisionConflict();
        } catch (PostMissing) {
            throw new RevisionContentMissing();
        }

        // The write has committed. Reuse the reviewed metadata so a later catalog
        // read cannot fail and prompt another restore of the same draft.
        return $this->document($item, $current);
    }

    private function document(EditorPost $item, ?RevisionDocument $current = null): RevisionDocument
    {
        $snapshot = [
            'title' => $item->title, 'slug' => $item->slug, 'document' => $item->document,
            'showTitle' => $item->showTitle, 'showDate' => $item->showDate,
            'seo' => $item->seo,
            'excerpt' => $item->excerpt, 'featuredImage' => $item->featuredImage,
            'taxonomyIds' => $item->taxonomyIds, 'reading' => $item->reading,
        ];

        if (null !== $current) {
            return new RevisionDocument($item->id, $item->title, $item->version, $snapshot, $current->editUrl, $current->valueLabels);
        }

        $labels = $slugs = [];
        foreach ($this->taxonomy->list() as $term) {
            $slugs[$term->id] = $term->slug;
            $labels[$term->id] = ucfirst($term->type).': '.$term->name;
        }

        $series = $this->series?->all() ?? [];

        return new RevisionDocument($item->id, $item->title, $item->version, $snapshot, $this->urls->generate('admin_post_editor_edit', ['id' => $item->id]), [
            'taxonomyIds' => $labels, 'taxonomySlugs' => $slugs,
            'series' => array_column($series, 'title', 'id'),
            'seriesSlugs' => array_column($series, 'slug', 'id'),
        ]);
    }
}
