<div class="csi-docs">
    <div class="docs-toolbar">
        <a href="{{ admin_url('docs') }}" class="btn btn-default"><i class="fa fa-arrow-left" aria-hidden="true"></i> 文档目录</a>
        <span class="text-muted docs-path">docs/{{ $document['path'] }}</span>
        <span class="text-muted">文件更新时间：{{ $document['updated_at'] }}</span>
    </div>
    <div class="box box-primary">
        <div class="box-body docs-reader">
            @if($html !== null)
                <article class="docs-markdown" data-mermaid-src="{{ asset('vendor/mermaid/mermaid.min.js') }}">{!! $html !!}</article>
            @else
                <h1>{{ $document['title'] }}</h1>
                <pre class="docs-source"><code>{{ $document['text'] }}</code></pre>
            @endif
        </div>
    </div>
</div>
