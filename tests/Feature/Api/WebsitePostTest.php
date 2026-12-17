<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\Website;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebsitePostTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The existing sample-data migration needs SQLite foreign keys disabled during setup.
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        DB::connection('sqlite')->statement('PRAGMA foreign_keys = ON');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_published_posts_are_available_on_the_public_blog_but_drafts_are_hidden(): void
    {
        [$admin, $website] = $this->makeWebsite();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput([
                'title' => 'Published article',
                'slug' => 'published-article',
                'status' => 'published',
            ]))
            ->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput([
                'title' => 'Private draft',
                'slug' => 'private-draft',
            ]))
            ->assertCreated();

        $this->getJson('/api/public-websites?host=blog.example.test&path=/blog')
            ->assertOk()
            ->assertJsonPath('blog.mode', 'listing')
            ->assertJsonCount(1, 'blog.posts')
            ->assertJsonPath('blog.posts.0.slug', 'published-article');

        $this->getJson('/api/public-websites?host=blog.example.test&path=/blog/private-draft')
            ->assertOk()
            ->assertJsonPath('blog.mode', 'post')
            ->assertJsonPath('blog.post', null);

        $this->get('http://blog.example.test/blog/private-draft')->assertNotFound();
    }

    public function test_post_layout_controls_are_saved_validated_and_restored_with_revisions(): void
    {
        [$admin, $website] = $this->makeWebsite();
        $layout = [
            'content_width' => 'fluid',
            'sidebar_enabled' => true,
            'sidebar_sections' => ['tags'],
            'sidebar_width' => 360,
            'hero_background_image' => 'https://cdn.example.test/post-hero.jpg',
            'hero_background_color' => '#3a4b5c',
            'hero_text_color' => '#f3f4f5',
            'hero_overlay_color' => '#aabbcc',
            'hero_overlay_opacity' => 60,
            'hero_vertical_padding' => 98,
        ];
        $created = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput([
                'layout' => $layout,
                'status' => 'published',
            ]))
            ->assertCreated()
            ->assertJsonPath('post.layout.content_width', 'fluid')
            ->assertJsonPath('post.layout.sidebar_sections.0', 'tags')
            ->assertJsonPath('post.layout.sidebar_width', 360)
            ->assertJsonPath('post.layout.hero_background_image', 'https://cdn.example.test/post-hero.jpg')
            ->assertJsonPath('post.layout.hero_background_color', '#3a4b5c')
            ->assertJsonPath('post.layout.hero_text_color', '#f3f4f5')
            ->assertJsonPath('post.layout.hero_overlay_color', '#aabbcc')
            ->assertJsonPath('post.layout.hero_overlay_opacity', 60)
            ->assertJsonPath('post.layout.hero_vertical_padding', 98);
        $postId = $created->json('post.id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/websites/{$website->id}/design", [
                'single_post_template' => [
                    'title_banner' => [
                        'background_image' => 'https://cdn.example.test/site-hero.jpg',
                        'background_color' => '#102030',
                        'text_color' => '#fafafa',
                        'overlay_color' => '#112233',
                        'overlay_opacity' => 25,
                        'vertical_padding' => 72,
                    ],
                ],
            ])->assertOk()
            ->assertJsonPath('design.single_post_template.title_banner.background_image', 'https://cdn.example.test/site-hero.jpg');

        $this->get('http://blog.example.test/blog/sample-article')
            ->assertOk()
            ->assertSee('class="public-blog-post-layout is-fluid has-sidebar"', false)
            ->assertSee('style="--public-blog-sidebar-max-width: 360px"', false)
            ->assertSee('src="https://cdn.example.test/post-hero.jpg"', false)
            ->assertSee('--public-blog-title-background: #3a4b5c; --public-blog-title-color: #f3f4f5; --public-blog-title-padding: 98px; --public-blog-title-overlay-color: #aabbcc; --public-blog-title-overlay-opacity: 0.6', false)
            ->assertSee('#updates')
            ->assertDontSee('<li>News</li>', false);

        $this->putJson("/api/websites/{$website->id}/posts/{$postId}", $this->postInput([
            'status' => 'published',
            'layout' => [
                'content_width' => 'container',
                'sidebar_enabled' => false,
                'sidebar_sections' => ['metadata', 'categories'],
                'sidebar_width' => 240,
                'hero_background_image' => null,
                'hero_background_color' => null,
                'hero_text_color' => null,
                'hero_overlay_color' => null,
                'hero_overlay_opacity' => null,
                'hero_vertical_padding' => null,
            ],
        ]))->assertOk()
            ->assertJsonPath('post.layout.content_width', 'container')
            ->assertJsonPath('post.layout.sidebar_enabled', false);

        $this->get('http://blog.example.test/blog/sample-article')
            ->assertOk()
            ->assertSee('class="public-blog-post-layout"', false)
            ->assertSee('src="https://cdn.example.test/site-hero.jpg"', false)
            ->assertSee('--public-blog-title-background: #102030; --public-blog-title-color: #fafafa; --public-blog-title-padding: 72px; --public-blog-title-overlay-color: #112233; --public-blog-title-overlay-opacity: 0.25', false)
            ->assertDontSee('aria-label="Post details"', false);

        $revisions = $this->getJson("/api/websites/{$website->id}/posts/{$postId}/revisions")
            ->assertOk()
            ->assertJsonPath('revisions.0.snapshot.layout.sidebar_width', 360)
            ->assertJsonPath('revisions.0.snapshot.layout.hero_background_image', 'https://cdn.example.test/post-hero.jpg')
            ->assertJsonPath('revisions.0.snapshot.layout.hero_overlay_opacity', 60)
            ->assertJsonPath('revisions.0.snapshot.layout.hero_vertical_padding', 98);
        $revisionId = $revisions->json('revisions.0.id');

        $this->postJson("/api/websites/{$website->id}/posts/{$postId}/revisions/{$revisionId}/restore")
            ->assertOk()
            ->assertJsonPath('post.layout.content_width', 'fluid')
            ->assertJsonPath('post.layout.sidebar_enabled', true)
            ->assertJsonPath('post.layout.sidebar_sections.0', 'tags')
            ->assertJsonPath('post.layout.sidebar_width', 360)
            ->assertJsonPath('post.layout.hero_background_image', 'https://cdn.example.test/post-hero.jpg')
            ->assertJsonPath('post.layout.hero_background_color', '#3a4b5c')
            ->assertJsonPath('post.layout.hero_text_color', '#f3f4f5')
            ->assertJsonPath('post.layout.hero_overlay_color', '#aabbcc')
            ->assertJsonPath('post.layout.hero_overlay_opacity', 60)
            ->assertJsonPath('post.layout.hero_vertical_padding', 98);

        $this->putJson("/api/websites/{$website->id}/posts/{$postId}", $this->postInput([
            'layout' => [
                'content_width' => 'container',
                'sidebar_enabled' => true,
                'sidebar_sections' => ['tags'],
                'sidebar_width' => 500,
            ],
        ]))->assertUnprocessable()
            ->assertInvalid(['layout.sidebar_width']);
    }

    public function test_admin_can_generate_a_blog_post_draft_without_saving_it(): void
    {
        [$admin, $website] = $this->makeWebsite();
        $content = [];
        foreach ([4, 4, 4, 3] as $sectionIndex => $paragraphCount) {
            $heading = 'Section '.($sectionIndex + 1).' overview';
            $content[] = [
                'type' => 'heading',
                'text' => $heading,
                'level' => 2,
                'items' => [],
            ];
            for ($paragraphIndex = 0; $paragraphIndex < $paragraphCount; $paragraphIndex++) {
                $paragraph = implode(' ', array_fill(0, 100, 'article'));
                $content[] = [
                    'type' => 'paragraph',
                    'text' => $paragraph,
                    'level' => 2,
                    'items' => [],
                ];
            }
        }
        $content[0]['heading'] = $content[0]['text'];
        unset($content[0]['text']);
        $content[1]['body'] = $content[1]['text'];
        unset($content[1]['text']);
        config(['seo.gemini.api_key' => 'test-key']);
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'steps' => [[
                    'type' => 'model_output',
                    'content' => [[
                        'type' => 'text',
                        'text' => json_encode([
                            'title' => 'A Better Sample Article',
                            'excerpt' => 'A useful summary for readers.',
                            'seo_title' => 'A Better Sample Article | Example blog',
                            'meta_description' => 'Explore practical ideas for the sample topic.',
                            'content' => $content,
                            'categories' => ['Guides'],
                            'tags' => ['sample topic'],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts/generate", [
                'title' => 'Sample article',
                'excerpt' => 'Existing context for the AI draft.',
            ])
            ->assertOk()
            ->assertJsonPath('draft.title', 'A Better Sample Article')
            ->assertJsonPath('draft.content.0.type', 'heading')
            ->assertJsonPath('draft.content.0.text', 'Section 1 overview')
            ->assertJsonPath('draft.content.1.text', implode(' ', array_fill(0, 100, 'article')))
            ->assertJsonPath('draft.content.0.level', 2)
            ->assertJsonPath('draft.categories.0', 'Guides')
            ->assertJsonPath('draft.tags.0', 'sample topic')
            ->assertJsonPath('draft.link_count', 3);

        $wordCount = collect($response->json('draft.content'))
            ->pluck('text')
            ->filter()
            ->flatMap(fn (string $text): array => preg_split('/\s+/', trim(strip_tags($text))) ?: [])
            ->count();
        $this->assertSame($wordCount, $response->json('draft.word_count'));
        $this->assertGreaterThanOrEqual(1500, $wordCount);
        $this->assertLessThanOrEqual(2000, $wordCount);
        $this->assertGreaterThanOrEqual(3, $response->json('draft.link_count'));
        $this->assertDatabaseCount('website_posts', 0);
    }

    public function test_short_generated_blog_content_is_returned_for_editing_with_word_count(): void
    {
        [$admin, $website] = $this->makeWebsite();
        config(['seo.gemini.api_key' => 'test-key']);
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'steps' => [[
                    'type' => 'model_output',
                    'content' => [[
                        'type' => 'text',
                        'text' => json_encode([
                            'title' => 'Short sample article',
                            'excerpt' => 'A short summary.',
                            'seo_title' => 'Short sample article',
                            'meta_description' => 'A short description.',
                            'content' => [
                                ['type' => 'heading', 'text' => 'Introduction', 'level' => 2],
                                [
                                    'type' => 'paragraph',
                                    'text' => 'A few words are not enough; read our helpful guide.',
                                    'links' => [['text' => 'helpful guide', 'path' => '/blog']],
                                ],
                                ['type' => 'paragraph', 'text' => 'This draft is too short.'],
                            ],
                            'categories' => [],
                            'tags' => [],
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts/generate", [
                'title' => 'Short sample article',
            ])
            ->assertOk()
            ->assertJsonPath('draft.content.1.text', 'A few words are not enough; read our <a href="/blog">helpful guide</a>.')
            ->assertJsonPath('draft.link_count', 3);

        $this->assertGreaterThan(12, $response->json('draft.word_count'));
        preg_match_all('/<a\b/i', collect($response->json('draft.content'))->pluck('text')->implode(' '), $links);
        $this->assertGreaterThanOrEqual(3, count($links[0]));
        $this->assertDatabaseCount('website_posts', 0);
    }

    public function test_admin_can_generate_only_a_blog_post_excerpt(): void
    {
        [$admin, $website] = $this->makeWebsite();
        config(['seo.gemini.api_key' => 'test-key']);
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'steps' => [[
                    'type' => 'model_output',
                    'content' => [[
                        'type' => 'text',
                        'text' => json_encode([
                            'excerpt' => 'A concise summary focused on the article topic.',
                        ], JSON_THROW_ON_ERROR),
                    ]],
                ]],
            ]),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts/generate-excerpt", [
                'title' => 'Sample article',
                'excerpt' => 'An older summary.',
            ])
            ->assertOk()
            ->assertExactJson(['excerpt' => 'A concise summary focused on the article topic.']);

        Http::assertSent(fn ($request) => str_contains($request->body(), 'Sample article')
            && str_contains($request->body(), 'An older summary.'));
        $this->assertDatabaseCount('website_posts', 0);
    }

    public function test_gemini_overload_is_retried_and_excerpt_generation_recovers(): void
    {
        [$admin, $website] = $this->makeWebsite();
        config(['seo.gemini.api_key' => 'test-key']);
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/interactions' => Http::sequence()
                ->push(['error' => ['message' => 'Temporarily overloaded.']], 503, ['Retry-After' => '0'])
                ->push(['error' => ['message' => 'Temporarily overloaded.']], 503, ['Retry-After' => '0'])
                ->push([
                    'status' => 'completed',
                    'steps' => [[
                        'type' => 'model_output',
                        'content' => [[
                            'type' => 'text',
                            'text' => json_encode(['excerpt' => 'Generation recovered after temporary overload.'], JSON_THROW_ON_ERROR),
                        ]],
                    ]],
                ]),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts/generate-excerpt", [
                'title' => 'Sample article',
            ])
            ->assertOk()
            ->assertExactJson(['excerpt' => 'Generation recovered after temporary overload.']);

        $this->assertCount(3, Http::recorded());
        $this->assertDatabaseCount('website_posts', 0);
    }

    public function test_admin_can_generate_only_post_seo_title_and_meta_description(): void
    {
        [$admin, $website] = $this->makeWebsite();
        config(['seo.gemini.api_key' => 'test-key']);
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/interactions' => Http::sequence()
                ->push([
                    'status' => 'completed',
                    'steps' => [[
                        'type' => 'model_output',
                        'content' => [[
                            'type' => 'text',
                            'text' => json_encode(['value' => 'A concise SEO title'], JSON_THROW_ON_ERROR),
                        ]],
                    ]],
                ])
                ->push([
                    'status' => 'completed',
                    'steps' => [[
                        'type' => 'model_output',
                        'content' => [[
                            'type' => 'text',
                            'text' => json_encode(['value' => 'A useful search description for the sample article.'], JSON_THROW_ON_ERROR),
                        ]],
                    ]],
                ]),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts/generate-field", [
                'field' => 'seo_title',
                'title' => 'Sample article',
                'excerpt' => 'A short article summary.',
                'current_value' => '',
            ])
            ->assertOk()
            ->assertExactJson(['value' => 'A concise SEO title']);

        $this->postJson("/api/websites/{$website->id}/posts/generate-field", [
            'field' => 'meta_description',
            'title' => 'Sample article',
            'excerpt' => 'A short article summary.',
            'current_value' => '',
        ])
            ->assertOk()
            ->assertExactJson(['value' => 'A useful search description for the sample article.']);

        $this->assertDatabaseCount('website_posts', 0);
    }

    public function test_laravel_public_routes_render_the_blog_listing_and_post_content(): void
    {
        [$admin, $website] = $this->makeWebsite();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput([
                'title' => 'Laravel-served article',
                'slug' => 'laravel-served-article',
                'status' => 'published',
            ]))
            ->assertCreated();

        $this->get('http://blog.example.test/blog')
            ->assertOk()
            ->assertSee('Laravel-served article')
            ->assertSee('A short article summary.');

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/websites/{$website->id}/design")
            ->assertOk()
            ->assertJsonCount(9, 'design.single_post_template.sections')
            ->assertJsonPath('design.single_post_template.title_banner.background_color', '#17212b');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/websites/{$website->id}/design", [
                'single_post_template' => [
                    'sections' => ['excerpt', 'metadata'],
                ],
            ])
            ->assertUnprocessable()
            ->assertInvalid(['single_post_template.sections']);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/websites/{$website->id}/design", [
                'single_post_template' => [
                    'title_banner' => ['background_color' => 'black'],
                ],
            ])
            ->assertUnprocessable()
            ->assertInvalid(['single_post_template.title_banner.background_color']);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/websites/{$website->id}/design", [
                'single_post_template' => [
                    'sections' => ['title', 'metadata', 'categories', 'content', 'tags', 'comments', 'comment_form', 'back_link'],
                    'title_banner' => [
                        'background_color' => '#101820',
                        'text_color' => '#ffffff',
                        'vertical_padding' => 80,
                        'overlay_color' => '#4321ab',
                        'overlay_opacity' => 30,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('design.single_post_template.title_banner.overlay_color', '#4321ab')
            ->assertJsonPath('design.single_post_template.title_banner.overlay_opacity', 30);

        $this->get('http://blog.example.test/blog/laravel-served-article')
            ->assertOk()
            ->assertSee('class="public-website-card public-website-card-post"', false)
            ->assertSee('class="public-blog-post-layout has-sidebar"', false)
            ->assertSee('class="public-blog-post-sidebar" aria-label="Post details"', false)
            ->assertSee('<h2>Post details</h2>', false)
            ->assertSee('<h2>Categories</h2>', false)
            ->assertSee('<h2>Tags</h2>', false)
            ->assertSee('A sample paragraph.')
            ->assertSee('Submit for approval')
            ->assertSee('not displayed publicly')
            ->assertDontSee('<p class="public-blog-excerpt">A short article summary.</p>', false)
            ->assertSee(
                'style="--public-blog-title-background: #101820; --public-blog-title-color: #ffffff; --public-blog-title-padding: 80px; --public-blog-title-overlay-color: #4321ab; --public-blog-title-overlay-opacity: 0.3"',
                false,
            )
            ->assertSeeInOrder([
                '<h1>Laravel-served article</h1>',
                '<div class="public-blog-content">',
                '<h2 id="public-blog-comment-form-heading">Leave a comment</h2>',
                'Submit for approval',
                'Back to all articles',
            ], false);

        $this->postJson('/api/public-websites/blog/laravel-served-article/comments', [
            'host' => 'blog.example.test',
            'author_name' => 'Reader',
            'author_email' => 'reader@example.test',
            'body' => 'A public comment.',
        ])->assertCreated();
        $commentId = DB::table('website_post_comments')->where('body', 'A public comment.')->value('id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/websites/{$website->id}/posts/comments/{$commentId}", [
                'status' => 'approved',
            ])
            ->assertOk();

        $this->get('http://blog.example.test/blog/laravel-served-article')
            ->assertOk()
            ->assertSee('A public comment.')
            ->assertSeeInOrder([
                '<h1>Laravel-served article</h1>',
                '<div class="public-blog-content">',
                '<h2 id="public-blog-comments-heading">Comments</h2>',
                'A public comment.',
                '<h2 id="public-blog-comment-form-heading">Leave a comment</h2>',
            ], false)
            ->assertDontSee('reader@example.test');
    }

    public function test_scheduled_posts_use_website_timezone_and_publish_when_due(): void
    {
        [$admin, $website] = $this->makeWebsite(['timezone' => 'America/New_York']);
        Carbon::setTestNow('2030-01-15 11:00:00 UTC');

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput([
                'title' => 'Scheduled article',
                'slug' => 'scheduled-article',
                'status' => 'scheduled',
                'scheduled_at' => '2030-01-15T12:00',
            ]))
            ->assertCreated()
            ->assertJsonPath('post.status', 'scheduled')
            ->assertJsonPath('post.scheduled_at', '2030-01-15T17:00:00+00:00');

        $postId = $response->json('post.id');
        Carbon::setTestNow('2030-01-15 17:01:00 UTC');
        $this->artisan('posts:publish-scheduled')->assertExitCode(0);
        $this->assertDatabaseHas('website_posts', [
            'id' => $postId,
            'status' => 'published',
            'scheduled_at' => null,
            'published_at' => '2030-01-15 17:01:00',
        ]);
    }

    public function test_public_comments_wait_for_approval_and_never_expose_email(): void
    {
        [$admin, $website] = $this->makeWebsite();
        $postResponse = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput([
                'title' => 'Commentable article',
                'slug' => 'commentable-article',
                'status' => 'published',
            ]))
            ->assertCreated();
        $postId = $postResponse->json('post.id');

        $this->postJson('/api/public-websites/blog/commentable-article/comments', [
            'host' => 'blog.example.test',
            'author_name' => 'Reader',
            'author_email' => 'reader@example.test',
            'body' => 'A thoughtful comment.',
        ])->assertCreated();
        $commentId = DB::table('website_post_comments')->value('id');

        $this->getJson('/api/public-websites?host=blog.example.test&path=/blog/commentable-article')
            ->assertOk()
            ->assertJsonCount(0, 'blog.post.comments');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/websites/{$website->id}/posts/comments/{$commentId}", [
                'status' => 'approved',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $this->getJson('/api/public-websites?host=blog.example.test&path=/blog/commentable-article')
            ->assertOk()
            ->assertJsonPath('blog.post.comments.0.author_name', 'Reader')
            ->assertJsonPath('blog.post.comments.0.body', 'A thoughtful comment.')
            ->assertJsonMissingPath('blog.post.comments.0.author_email');

        $this->assertDatabaseHas('website_post_comments', [
            'id' => $commentId,
            'post_id' => $postId,
            'author_email' => 'reader@example.test',
            'status' => 'approved',
        ]);
    }

    public function test_post_revisions_can_restore_content_without_changing_publication_status(): void
    {
        [$admin, $website] = $this->makeWebsite();
        $created = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput([
                'title' => 'Original title',
                'slug' => 'original-title',
                'status' => 'published',
            ]))
            ->assertCreated();
        $postId = $created->json('post.id');

        $this->putJson("/api/websites/{$website->id}/posts/{$postId}", $this->postInput([
            'title' => 'Updated title',
            'slug' => 'updated-title',
            'status' => 'published',
        ]))->assertOk();

        $revisions = $this->getJson("/api/websites/{$website->id}/posts/{$postId}/revisions")
            ->assertOk()
            ->assertJsonCount(1, 'revisions');
        $revisionId = $revisions->json('revisions.0.id');

        $this->postJson("/api/websites/{$website->id}/posts/{$postId}/revisions/{$revisionId}/restore")
            ->assertOk()
            ->assertJsonPath('post.title', 'Original title')
            ->assertJsonPath('post.status', 'published');
    }

    public function test_revision_history_retains_only_the_latest_twenty_snapshots(): void
    {
        [$admin, $website] = $this->makeWebsite();
        $postResponse = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput())
            ->assertCreated();
        $postId = $postResponse->json('post.id');

        for ($version = 1; $version <= 21; $version++) {
            $this->putJson("/api/websites/{$website->id}/posts/{$postId}", $this->postInput([
                'title' => "Article version {$version}",
            ]))->assertOk();
        }

        $this->getJson("/api/websites/{$website->id}/posts/{$postId}/revisions")
            ->assertOk()
            ->assertJsonCount(20, 'revisions');
    }

    public function test_rich_text_formatting_is_rendered_and_unsafe_markup_is_removed(): void
    {
        [$admin, $website] = $this->makeWebsite();
        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput([
                'status' => 'published',
                'featured_image' => 'https://cdn.example.test/article-feature.jpg',
                'content' => [[
                    'id' => 'paragraph-1',
                    'type' => 'paragraph',
                    'text' => '<p>Use <strong>bold</strong> and <a href="https://example.test" onclick="alert(3)">links</a><script>alert(1)</script>.</p>',
                ], [
                    'id' => 'heading-1',
                    'type' => 'heading',
                    'text' => 'Primary heading',
                    'level' => 6,
                ], [
                    'id' => 'list-1',
                    'type' => 'list',
                    'items' => ['First numbered step', 'Second numbered step'],
                    'ordered' => true,
                ]],
            ]))
            ->assertCreated()
            ->assertJsonPath(
                'post.content.0.text',
                '<p>Use <strong>bold</strong> and <a href="https://example.test">links</a>.</p>',
            )
            ->assertJsonPath('post.content.1.level', 6);

        $this->get('http://blog.example.test/blog/'.$response->json('post.slug'))
            ->assertOk()
            ->assertSee(
                '<img class="public-blog-title-image" src="https://cdn.example.test/article-feature.jpg" alt="" aria-hidden="true">',
                false,
            )
            ->assertDontSee('public-blog-article-image', false)
            ->assertSee('<strong>bold</strong>', false)
            ->assertSee('<a href="https://example.test">links</a>', false)
            ->assertSee('<h6>Primary heading</h6>', false)
            ->assertSee('<ol>', false)
            ->assertSee('First numbered step')
            ->assertDontSee('onclick')
            ->assertDontSee('alert(1)');

        $postId = $response->json('post.id');
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/websites/{$website->id}/posts/{$postId}", $this->postInput([
                'status' => 'published',
                'content' => [[
                    'id' => 'paragraph-1',
                    'type' => 'paragraph',
                    'text' => '<p>Updated published content with an <a href="/blog">internal link</a>.</p>',
                ]],
            ]))
            ->assertOk()
            ->assertJsonPath(
                'post.content.0.text',
                '<p>Updated published content with an <a href="/blog">internal link</a>.</p>',
            );

        $this->get('http://blog.example.test/blog/'.$response->json('post.slug'))
            ->assertOk()
            ->assertSee('Updated published content', false)
            ->assertSee('<a href="/blog">internal link</a>', false)
            ->assertDontSee('Use <strong>bold</strong>', false);
    }

    public function test_unsafe_image_block_urls_are_rejected(): void
    {
        [$admin, $website] = $this->makeWebsite();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/websites/{$website->id}/posts", $this->postInput([
                'content' => [
                    ['id' => 'image-1', 'type' => 'image', 'src' => 'javascript:alert(1)', 'alt' => 'Unsafe'],
                ],
            ]))
            ->assertUnprocessable()
            ->assertInvalid('content.0.src');
    }

    /**
     * @return array{User, Website}
     */
    private function makeWebsite(array $attributes = []): array
    {
        $admin = User::factory()->create(['role_id' => 2]);
        $website = Website::query()->create(array_merge([
            'name' => 'Example blog',
            'url' => 'https://blog.example.test/',
            'domain' => 'blog.example.test',
            'status' => 'active',
            'admin_id' => $admin->id,
        ], $attributes));

        return [$admin, $website];
    }

    /**
     * @return array<string, mixed>
     */
    private function postInput(array $overrides = []): array
    {
        return array_merge([
            'title' => 'A sample article',
            'slug' => 'sample-article',
            'excerpt' => 'A short article summary.',
            'content' => [
                ['id' => 'block-1', 'type' => 'paragraph', 'text' => 'A sample paragraph.'],
            ],
            'status' => 'draft',
            'scheduled_at' => null,
            'featured_image' => null,
            'allow_comments' => true,
            'seo_title' => null,
            'meta_description' => null,
            'categories' => ['News'],
            'tags' => ['updates'],
        ], $overrides);
    }
}
