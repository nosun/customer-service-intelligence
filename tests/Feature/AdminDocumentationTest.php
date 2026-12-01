<?php

namespace Tests\Feature;

use App\Services\Documentation\ProjectDocumentation;
use Encore\Admin\Auth\Database\Administrator;
use Encore\Admin\Auth\Database\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class AdminDocumentationTest extends TestCase
{
    use RefreshDatabase;

    private string $docsRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->docsRoot = sys_get_temp_dir().'/csi-docs-'.bin2hex(random_bytes(8));
        File::makeDirectory($this->docsRoot.'/runbooks', 0755, true);
        File::makeDirectory($this->docsRoot.'/policies', 0755, true);
        File::put($this->docsRoot.'/runbooks/guide.md', <<<'MD'
        # 操作指南

        ## First step

        独特正文关键词

        | 项目 | 状态 |
        | --- | --- |
        | 文档 | 已就绪 |

        [政策](../policies/return%20policy.md#returns)
        [当前章节](#first-step)
        [官网](https://example.com/docs)
        [越界](../../private.md)
        [危险链接](javascript:alert%281%29)

        <script>alert('unsafe')</script>

        ```mermaid
        flowchart LR
          A[开始] --> B[结束]
        ```
        MD);
        File::put($this->docsRoot.'/policies/return policy.md', "# Return policy\n\n## Returns\n\nPolicy content");
        File::put($this->docsRoot.'/report.json', '{"html":"<script>unsafe()</script>"}');
        File::put($this->docsRoot.'/runbooks/changes.patch', "+example\n-previous");
        File::put($this->docsRoot.'/.env', 'PRIVATE_ENV_SENTINEL');
        $this->app->instance(ProjectDocumentation::class, new ProjectDocumentation($this->docsRoot));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->docsRoot);
        parent::tearDown();
    }

    public function test_guests_must_log_in_for_both_directory_and_documents(): void
    {
        $this->get('/admin/docs')->assertRedirect('/admin/auth/login');
        $this->get('/admin/docs/runbooks/guide.md')->assertRedirect('/admin/auth/login');
        $this->get('/admin/docs/report.json')->assertRedirect('/admin/auth/login');
    }

    public function test_directory_groups_documents_and_searches_body_with_category_filter(): void
    {
        $this->signIn();
        $this->get('/admin/docs')->assertOk()->assertSee('操作指南')->assertSee('Return policy')
            ->assertSee('report.json')->assertSee('changes.patch')->assertDontSee('PRIVATE_ENV_SENTINEL');
        $this->get('/admin/docs?q='.urlencode('独特正文关键词'))->assertOk()
            ->assertSee('操作指南')->assertDontSee('Return policy');
        $this->get('/admin/docs?category=policies')->assertOk()
            ->assertSee('Return policy')->assertDontSee('操作指南');
        $this->get('/admin/docs?category=_root')->assertOk()
            ->assertSee('report.json')->assertDontSee('操作指南')->assertDontSee('Return policy');
        $this->get('/admin/docs?q=unmatched-query')->assertOk()->assertSee('没有找到匹配的文档');
    }

    public function test_markdown_renders_tables_anchors_and_safe_relative_links(): void
    {
        $this->signIn();
        $this->get('/admin/docs/runbooks/guide.md')->assertOk()
            ->assertSee('<h1', false)->assertSee('<table>', false)
            ->assertSee('id="first-step"', false)->assertSee('class="table-of-contents"', false)
            ->assertSee('href="#first-step"', false)
            ->assertSee('/admin/docs/policies/return%20policy.md#returns', false)
            ->assertSee('href="https://example.com/docs"', false)
            ->assertSee('aria-disabled="true"', false)
            ->assertSee('class="language-mermaid"', false)
            ->assertSee('/vendor/mermaid/mermaid.min.js', false)
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee("<script>alert('unsafe')</script>", false)
            ->assertDontSee('href="javascript:alert', false);
        $this->get('/admin/docs/policies/return%20policy.md')->assertOk()->assertSee('Policy content');
    }

    public function test_text_attachments_are_escaped_and_read_from_disk_on_each_request(): void
    {
        $this->signIn();
        $this->get('/admin/docs/report.json')->assertOk()->assertSee('&lt;script&gt;unsafe()', false)
            ->assertDontSee('<script>unsafe()</script>', false);
        File::put($this->docsRoot.'/report.json', '{"version":"updated immediately"}');
        $this->get('/admin/docs/report.json')->assertOk()->assertSee('updated immediately');
    }

    public function test_missing_files_traversal_and_symlinks_outside_docs_are_rejected(): void
    {
        $outside = $this->docsRoot.'-outside.md';
        File::put($outside, 'OUTSIDE_SECRET_SENTINEL');
        symlink($outside, $this->docsRoot.'/outside.md');
        try {
            $this->signIn();
            foreach (['missing.md', '.env', '../README.md', '%2e%2e/README.md', '%252e%252e/README.md', 'runbooks%5cguide.md', 'outside.md'] as $path) {
                $this->get('/admin/docs/'.$path)->assertNotFound()->assertDontSee('OUTSIDE_SECRET_SENTINEL');
            }
            $this->get('/admin/docs')->assertOk()->assertDontSee('outside.md')->assertDontSee('OUTSIDE_SECRET_SENTINEL');
        } finally {
            File::delete($outside);
        }
    }

    public function test_documentation_menu_is_registered(): void
    {
        $this->assertDatabaseHas(config('admin.database.menu_table'), ['uri' => 'docs', 'title' => '项目文档']);
    }

    private function signIn(): void
    {
        $admin = Administrator::create(['username' => 'docs-test', 'password' => bcrypt('test-password'), 'name' => 'Docs Tester']);
        $admin->roles()->attach(Role::where('slug', 'administrator')->firstOrFail());
        $this->actingAs($admin, 'admin');
    }
}
