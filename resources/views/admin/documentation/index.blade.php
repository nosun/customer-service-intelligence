<div class="csi-docs">
    <div class="box box-primary">
        <div class="box-body">
            <form method="get" action="{{ admin_url('docs') }}" class="docs-search" role="search">
                <div class="form-group">
                    <label for="docs-query">搜索文档</label>
                    <input id="docs-query" class="form-control" type="search" name="q" value="{{ $query }}" maxlength="150" placeholder="搜索标题、路径或正文">
                </div>
                <div class="form-group">
                    <label for="docs-category">分类</label>
                    <select id="docs-category" class="form-control" name="category">
                        <option value="">全部分类</option>
                        @foreach($categories as $key => $amount)
                            <option value="{{ $key }}" @selected($category === $key)>{{ $labels[$key] ?? $key }}（{{ $amount }}）</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="btn btn-primary">搜索</button>
                @if($query !== '' || $category !== '')
                    <a href="{{ admin_url('docs') }}" class="btn btn-default">重置</a>
                @endif
            </form>
            <p class="text-muted">共 {{ $total }} 份文档@if($query !== '' || $category !== '')，匹配 {{ $count }} 份@endif。内容随项目文档更新，刷新即可查看。</p>
        </div>
    </div>
    @forelse($groups as $key => $documents)
        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">{{ $labels[$key] ?? $key }} <small>{{ $documents->count() }} 份</small></h3>
            </div>
            <div class="box-body no-padding table-responsive">
                <table class="table table-hover docs-list">
                    <thead><tr><th>文档</th><th class="docs-format">格式</th><th class="docs-updated">文件更新时间</th></tr></thead>
                    <tbody>
                        @foreach($documents as $document)
                            <tr>
                                <td>
                                    <a href="{{ app(\App\Services\Documentation\ProjectDocumentation::class)->url($document['path']) }}">{{ $document['title'] }}</a>
                                    <div class="text-muted docs-path">{{ $document['path'] }}</div>
                                </td>
                                <td class="docs-format"><span class="label label-default">{{ strtoupper($document['extension']) }}</span></td>
                                <td class="docs-updated text-muted">{{ $document['updated_at'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @empty
        <div class="box"><div class="box-body text-muted">没有找到匹配的文档，请调整搜索关键词或分类。</div></div>
    @endforelse
</div>
