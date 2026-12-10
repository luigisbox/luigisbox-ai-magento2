<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Api\Data\StoreInterface;

/**
 * Blog posts as article documents, from third-party blog extensions. Supported: Magefan Blog
 * and Mageplaza Blog; when a shop has both, Magefan's posts are sent.
 *
 * An article belongs in a store view's catalog when its post is enabled, assigned to that
 * store view (or to all) and already published. Posts scheduled for later, and changes to blog
 * categories, reach the catalog with the next reconciliation.
 */
class Articles
{
    private const MAGEFAN = 'Magefan_Blog';
    private const MAGEPLAZA = 'Mageplaza_Blog';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ModuleManager $moduleManager,
        // The blog extensions are optional, so their classes are fetched only when one is enabled.
        private readonly ObjectManagerInterface $objectManager,
        private readonly PlainText $plainText,
    ) {
    }

    /** Whether a supported blog extension is enabled. */
    public function isAvailable(): bool
    {
        return $this->blog() !== null;
    }

    /**
     * IDs of every post that belongs in the store view's catalog.
     *
     * @return int[]
     */
    public function publishedIds(StoreInterface $store): array
    {
        $collection = $this->published($store);
        if ($collection === null) {
            return [];
        }
        // Loaded, not getAllIds(): Magefan applies its store filter only when the collection loads.
        $posts = $collection->addFieldToSelect('post_id')->getItems();

        return array_map('intval', array_keys($posts));
    }

    /**
     * Documents for the given posts, keyed by `@id` (`article/12`); a post that does not
     * belong in the store view's catalog maps to null (delete).
     *
     * @param int[] $ids
     * @return array<string, array|null>
     */
    public function documents(StoreInterface $store, array $ids): array
    {
        $result = array_fill_keys(array_map(fn (int $id) => 'article/' . $id, $ids), null);
        $blog = $this->blog();
        $collection = $ids === [] ? null : $this->published($store);
        if ($collection === null) {
            return $result;
        }
        // Both extensions key posts by post_id.
        $posts = $collection->addFieldToFilter('main_table.post_id', ['in' => $ids])->getItems();
        $categories = $this->categoryNames($blog, $store, array_map('intval', array_keys($posts)));
        foreach ($posts as $postId => $post) {
            $postCategories = $categories[(int)$postId] ?? [];
            $result['article/' . $postId] = $this->document($blog, $store, (int)$postId, $post, $postCategories);
        }

        return $result;
    }

    /** The enabled blog extension, or null when there is none. */
    private function blog(): ?string
    {
        foreach ([self::MAGEFAN, self::MAGEPLAZA] as $module) {
            if ($this->moduleManager->isEnabled($module)) {
                return $module;
            }
        }

        return null;
    }

    /** The posts that belong in the store view's catalog, or null without a blog extension. */
    private function published(StoreInterface $store): ?object
    {
        $storeId = (int)$store->getId();

        return match ($this->blog()) {
            self::MAGEFAN => $this->objectManager
                ->get(\Magefan\Blog\Model\ResourceModel\Post\CollectionFactory::class)->create()
                ->addActiveFilter()
                ->addStoreFilter($storeId),
            // getPostList() keeps enabled posts of the store view (or of all) published by now.
            self::MAGEPLAZA => $this->objectManager->get(\Mageplaza\Blog\Helper\Data::class)->getPostList($storeId),
            default => null,
        };
    }

    /**
     * @param string[] $categories
     */
    private function document(string $blog, StoreInterface $store, int $postId, object $post, array $categories): array
    {
        if ($blog === self::MAGEFAN) {
            $url = (string)$post->getPostUrl();
            $image = (string)$post->getFeaturedImage();
            $content = (string)$post->getContent();
            $published = (string)$post->getPublishTime();
        } else {
            $url = (string)$post->getUrl((int)$store->getId());
            $image = (string)$post->getUrlImage();
            $content = (string)$post->getPostContent();
            $published = (string)$post->getPublishDate();
        }
        $document = [
            '@id' => 'article/' . $postId,
            '@type' => 'article',
            '@title' => trim((string)($post->getTitle() ?? $post->getName())),
            'url' => $url,
        ];
        if ($image !== '') {
            $document['image_link'] = $image;
        }
        $text = $this->plainText->of($content);
        if ($text !== '') {
            $document['description'] = $text;
        }
        if ($categories !== []) {
            $document['categories'] = $categories;
        }
        if ($published !== '') {
            $document['published_at'] = substr($published, 0, 10);
        }

        return $document;
    }

    /**
     * Names of the active blog categories each post is in, for this store view.
     *
     * @param int[] $postIds
     * @return array<int, string[]> post ID => category names, sorted
     */
    private function categoryNames(string $blog, StoreInterface $store, array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $storeId = (int)$store->getId();
        if ($blog === self::MAGEFAN) {
            $select = $connection->select()
                ->from(['link' => $this->resource->getTableName('magefan_blog_post_category')], ['post_id'])
                ->join(
                    ['category' => $this->resource->getTableName('magefan_blog_category')],
                    'category.category_id = link.category_id',
                    ['name' => 'title']
                )
                ->join(
                    ['store' => $this->resource->getTableName('magefan_blog_category_store')],
                    'store.category_id = category.category_id',
                    []
                )
                ->where('category.is_active = 1')
                ->where('store.store_id IN (?)', [0, $storeId]);
        } else {
            $select = $connection->select()
                ->from(['link' => $this->resource->getTableName('mageplaza_blog_post_category')], ['post_id'])
                ->join(
                    ['category' => $this->resource->getTableName('mageplaza_blog_category')],
                    'category.category_id = link.category_id',
                    ['name']
                )
                ->where('category.enabled = 1')
                ->where('FIND_IN_SET(0, category.store_ids) OR FIND_IN_SET(?, category.store_ids)', $storeId);
        }
        $select->distinct()->where('link.post_id IN (?)', $postIds);

        $names = [];
        foreach ($connection->fetchAll($select) as $row) {
            $name = trim((string)$row['name']);
            if ($name !== '') {
                $names[(int)$row['post_id']][] = $name;
            }
        }

        return array_map(function (array $list) {
            $list = array_values(array_unique($list));
            sort($list);

            return $list;
        }, $names);
    }
}
