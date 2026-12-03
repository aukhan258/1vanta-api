<?php

namespace App\Services;

use App\Models\Website;
use Illuminate\Support\Facades\DB;

class WebsiteCreationService
{
    public function __construct(private WebsiteDesignService $design) {}

    public function create(array $attributes): Website
    {
        return DB::transaction(function () use ($attributes): Website {
            $startedAt = now();
            $settings = $attributes['settings'] ?? [];
            $settings['design'] = $this->design->defaultSelections();

            $website = Website::query()->create([
                ...$attributes,
                'settings' => $settings,
                'creation_status' => 'creating',
                'creation_started_at' => $startedAt,
                'creation_ends_at' => $startedAt->copy()->addMinutes(10),
            ]);

            $website->pages()->createMany($this->starterPages($website));

            return $website->refresh();
        });
    }

    public function completeIfExpired(Website $website): Website
    {
        if (
            $website->creation_status !== 'creating'
            || ! $website->creation_ends_at
            || $website->creation_ends_at->isFuture()
        ) {
            return $website;
        }

        return DB::transaction(function () use ($website): Website {
            $lockedWebsite = Website::query()
                ->lockForUpdate()
                ->findOrFail($website->getKey());

            if (
                $lockedWebsite->creation_status !== 'creating'
                || ! $lockedWebsite->creation_ends_at
                || $lockedWebsite->creation_ends_at->isFuture()
            ) {
                return $lockedWebsite;
            }

            $lockedWebsite->update(['creation_status' => 'ready']);

            return $lockedWebsite->refresh();
        });
    }

    /**
     * @return array{status: string, endsAt: ?string, remainingSeconds: int}
     */
    public function status(Website $website): array
    {
        $website = $this->completeIfExpired($website);
        $endsAt = $website->creation_ends_at;

        return [
            'status' => $website->creation_status,
            'endsAt' => $endsAt?->toIso8601String(),
            'remainingSeconds' => $website->creation_status === 'creating' && $endsAt
                ? max(0, $endsAt->getTimestamp() - now()->getTimestamp())
                : 0,
        ];
    }

    private function starterPages(Website $website): array
    {
        $name = $website->name;
        $category = trim((string) $website->category) ?: 'Other';
        $description = trim((string) $website->description);
        $copy = $this->categoryCopy($category);
        $summary = $description !== '' ? $description : $copy['summary'];

        return [
            $this->page(
                'Home',
                'home',
                '/',
                [
                    $name,
                    $copy['home'],
                    $summary,
                    'Explore what '.$name.' has to offer.',
                ],
                0,
                'published',
            ),
            $this->page(
                'About Us',
                'about-us',
                '/about',
                [
                    'About '.$name,
                    $summary,
                    $copy['about'],
                    'Our approach',
                    'We focus on clear communication, thoughtful work, and a helpful experience for every visitor.',
                ],
                1,
                'published',
            ),
            $this->page(
                'Contact Us',
                'contact-us',
                '/contact',
                [
                    'Contact '.$name,
                    $copy['contact'],
                    'Add your preferred email address, phone number, and business hours before publishing this page.',
                ],
                2,
                'published',
            ),
            $this->page(
                'Privacy Policy',
                'privacy-policy',
                '/privacy-policy',
                [
                    'Privacy Policy',
                    'Draft content for '.$name.'. Review and replace this page with an accurate policy before publication.',
                    'Explain what personal information this website collects, why it is used, how long it is retained, and which service providers may process it.',
                    'Add the applicable privacy rights, contact details, and effective date. Obtain legal review before publishing.',
                ],
                3,
                'draft',
            ),
            $this->page(
                'Cookie Policy',
                'cookie-policy',
                '/cookie-policy',
                [
                    'Cookie Policy',
                    'Draft content for '.$name.'. Confirm the cookies and similar technologies this website actually uses before publication.',
                    'For each technology, describe its purpose, provider, and duration. Explain how visitors can manage their choices.',
                    'Add the privacy contact and effective date. Obtain legal review before publishing.',
                ],
                4,
                'draft',
            ),
            $this->page(
                'Terms and Conditions',
                'terms-and-conditions',
                '/terms-and-conditions',
                [
                    'Terms and Conditions',
                    'Draft content for '.$name.'. Replace this starter text with terms that accurately describe the business and services.',
                    'Cover permitted use, purchases or bookings where applicable, cancellations, intellectual property, liability, and dispute handling.',
                    'Add the legal entity, governing law, contact details, and effective date. Obtain legal review before publication.',
                ],
                5,
                'draft',
            ),
        ];
    }

    private function page(
        string $title,
        string $slug,
        string $path,
        array $content,
        int $sortOrder,
        string $status = 'published',
    ): array {
        $text = implode("\n\n", array_filter($content, fn (string $part): bool => trim($part) !== ''));

        return [
            'title' => $title,
            'slug' => $slug,
            'path' => $path,
            'content' => $text,
            'status' => $status,
            'sort_order' => $sortOrder,
            'seo_title' => $title,
            'meta_description' => mb_substr($text, 0, 250),
        ];
    }

    /**
     * @return array{summary: string, home: string, about: string, contact: string}
     */
    private function categoryCopy(string $category): array
    {
        return match (mb_strtolower($category)) {
            'business' => [
                'summary' => 'A place to learn about our services, approach, and how to get in touch.',
                'home' => 'Discover practical services and a clear way to start a conversation.',
                'about' => 'Share the story behind the business, the people involved, and the values that guide your work.',
                'contact' => 'Tell us what you are looking for and how we can follow up.',
            ],
            'portfolio' => [
                'summary' => 'A curated collection of work, projects, and creative practice.',
                'home' => 'Explore selected work and the ideas behind each project.',
                'about' => 'Introduce the creator, describe your process, and explain the perspective behind your work.',
                'contact' => 'For project enquiries, collaborations, or questions, add your preferred contact details.',
            ],
            'blog' => [
                'summary' => 'Stories, ideas, and useful perspectives gathered in one place.',
                'home' => 'Read the latest articles and browse topics that matter to you.',
                'about' => 'Explain the purpose of the publication, who it is for, and the subjects it covers.',
                'contact' => 'Send editorial questions, feedback, and collaboration requests using the contact details added here.',
            ],
            'e-commerce', 'ecommerce', 'e-commerce store' => [
                'summary' => 'A storefront introduction for products, collections, and customer support.',
                'home' => 'Browse featured products and discover collections selected for your needs.',
                'about' => 'Share the story of the store, how products are selected, and what customers can expect.',
                'contact' => 'Add customer support contact details and information about order enquiries and returns.',
            ],
            default => [
                'summary' => 'An introduction to '.$category.' and the information visitors need to get started.',
                'home' => 'Welcome visitors and introduce the purpose of this website.',
                'about' => 'Describe the people, purpose, and values behind this website.',
                'contact' => 'Provide a clear way for visitors to ask questions or get in touch.',
            ],
        };
    }
}
