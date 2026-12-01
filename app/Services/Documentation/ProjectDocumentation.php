<?php

namespace App\Services\Documentation;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Extension\TableOfContents\TableOfContentsExtension;
use League\CommonMark\MarkdownConverter;

class ProjectDocumentation
{
    public const CATEGORY_LABELS = [
        'architecture' => '架构与方案',
        'runbooks' => '操作手册',
        'policies' => '业务政策',
        'workflows' => '业务流程',
        'discovery' => '调研与设计',
        'research' => '研究记录',
        'reviews' => '审查记录',
        'api' => 'API 文档',
        'benchmark' => '基准与标注',
        'knowledge-candidates' => '候选知识',
        'superpowers' => '实施计划',
        'patches' => '补丁记录',
        '_root' => '其他文档',
    ];

    private const EXTENSIONS = ['md', 'json', 'csv', 'txt', 'patch'];

    private readonly string $root;

    public function __construct(?string $root = null)
    {
        $this->root = realpath($root ?? base_path('docs')) ?: '';
    }

    public function documents(): Collection
    {
        if ($this->root === '') {
            return collect();
        }

        return collect(File::allFiles($this->root))
            ->filter(fn ($file): bool => $this->resolve($file->getRelativePathname()) !== null)
            ->map(fn ($file): array => $this->document($file->getRelativePathname()))
            ->sortBy('path', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function document(string $path): array
    {
        $resolved = $this->resolve($path);
        abort_if($resolved === null, 404, '文档不存在');
        $text = File::get($resolved);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $title = $extension === 'md' && preg_match('/^#\s+(.+)$/mu', $text, $matches)
            ? trim($matches[1]) : basename($path);

        return [
            'path' => $path,
            'title' => $title,
            'category' => str_contains($path, '/') ? explode('/', $path)[0] : '_root',
            'extension' => $extension,
            'text' => $text,
            'updated_at' => date('Y-m-d H:i', filemtime($resolved)),
        ];
    }

    public function url(string $path): string
    {
        return admin_url('docs/'.implode('/', array_map('rawurlencode', explode('/', $path))));
    }

    public function render(array $document): string
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 50,
            'heading_permalink' => [
                'apply_id_to_heading' => true,
                'id_prefix' => '',
                'fragment_prefix' => '',
                'insert' => 'after',
                'symbol' => '',
            ],
            'table_of_contents' => ['min_heading_level' => 2, 'max_heading_level' => 3],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new GithubFlavoredMarkdownExtension);
        $environment->addExtension(new HeadingPermalinkExtension);
        $environment->addExtension(new TableOfContentsExtension);
        $environment->addEventListener(DocumentParsedEvent::class, function (DocumentParsedEvent $event) use ($document): void {
            foreach ($event->getDocument()->iterator() as $node) {
                if (! $node instanceof Link) {
                    continue;
                }
                $url = $node->getUrl();
                if ($url === '' || str_starts_with($url, '#') || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $url)) {
                    continue;
                }
                $target = $this->relativeTarget($document['path'], $url);
                if ($target !== null) {
                    $node->setUrl($target);
                } else {
                    // Repository files outside docs are not exposed by this reader.
                    $node->setUrl('');
                    $node->data->set('attributes/aria-disabled', 'true');
                    $node->setTitle('此链接指向文档目录以外或不存在的文件，请在项目中查看：'.$url);
                }
            }
        });

        return (string) (new MarkdownConverter($environment))->convert($document['text']);
    }

    private function resolve(string $path): ?string
    {
        if ($this->root === '' || $path === '' || str_contains($path, '\\') || str_contains($path, "\0")
            || str_starts_with($path, '/') || array_intersect(explode('/', $path), ['.', '..'])
            || ! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
            return null;
        }
        $resolved = realpath($this->root.'/'.$path);

        return $resolved !== false && str_starts_with($resolved, $this->root.DIRECTORY_SEPARATOR)
            && is_file($resolved) && is_readable($resolved) ? $resolved : null;
    }

    private function relativeTarget(string $source, string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }
        $path = rawurldecode($parts['path'] ?? '');
        if (str_starts_with($path, '/docs/')) {
            $segments = [];
            $path = substr($path, 6);
        } elseif (str_starts_with($path, '/')) {
            return null;
        } else {
            $segments = dirname($source) === '.' ? [] : explode('/', dirname($source));
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);
            } else {
                $segments[] = $segment;
            }
        }
        $target = implode('/', $segments);
        if ($this->resolve($target) === null) {
            return null;
        }

        return $this->url($target).(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }
}
