<?php

namespace App\Admin\Controllers;

use App\Http\Controllers\Controller;
use App\Services\Documentation\ProjectDocumentation;
use Encore\Admin\Facades\Admin;
use Encore\Admin\Layout\Content;
use Illuminate\Http\Request;

class DocumentationController extends Controller
{
    public function index(Request $request, Content $content, ProjectDocumentation $documentation): Content
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:100'],
        ]);
        $documents = $documentation->documents();
        $categories = $documents->groupBy('category')->map->count();
        $query = trim($filters['q'] ?? '');
        $category = $filters['category'] ?? '';
        $filtered = $documents->filter(fn (array $document): bool => ($category === '' || $document['category'] === $category)
            && ($query === '' || mb_stripos($document['path'].' '.$document['title'].' '.$document['text'], $query) !== false)
        );

        return $content->title('项目文档')->description('浏览 docs 目录中的文档')
            ->body(view('admin.documentation.index', [
                'groups' => $filtered->groupBy('category'),
                'categories' => $categories,
                'labels' => ProjectDocumentation::CATEGORY_LABELS,
                'query' => $query,
                'category' => $category,
                'total' => $documents->count(),
                'count' => $filtered->count(),
            ]));
    }

    public function show(string $path, Content $content, ProjectDocumentation $documentation): Content
    {
        $document = $documentation->document($path);
        Admin::script('window.CSIDocumentation && window.CSIDocumentation.render();');

        return $content->title('项目文档')->description($document['title'])
            ->body(view('admin.documentation.show', [
                'document' => $document,
                'html' => $document['extension'] === 'md' ? $documentation->render($document) : null,
            ]));
    }
}
