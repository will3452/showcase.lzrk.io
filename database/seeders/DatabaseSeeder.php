<?php

namespace Database\Seeders;

use App\Models\ContentEntry;
use App\Services\ContentPublisher;
use Illuminate\Database\Seeder;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DatabaseSeeder extends Seeder
{
    public function run(ContentPublisher $publisher): void
    {
        $resume = [
            'title' => 'Résumé',
            'summary' => 'Software development, backend design, and systems architecture.',
            'body' => <<<'MARKDOWN'
                ## Experience

                **Software Developer, Systems Architecture**

                I work on full-stack development and backend design and served as core architect for a Learning Management System and a Campus Management System.

                For the LMS, I chose PostgreSQL with pgvector to support AI search across course content and keep vector storage and retrieval within PostgreSQL.

                ## Technical skills

                TypeScript, Nuxt, Vue, Node.js, Hono, REST APIs, PostgreSQL, Redis, pgvector, Docker, NGINX, and Linux.

                I use coding agents for bug fixes and small features. Before merging, I review the diff, run tests, and try the affected workflow.

                ## Education and recognition

                Studied IT at AMA College–Tarlac. Won gold in IT Network Administration at the 2019 Provincial Skills Competition and was selected to represent Tarlac at the regional competition.
                MARKDOWN,
        ];

        $resumeAsset = __DIR__.'/assets/william-galas-resume.pdf';

        if (is_file($resumeAsset)) {
            $resume['pdf_path'] = 'showcase/resumes/william-galas-initial.pdf';

            if (! Storage::disk('local')->exists($resume['pdf_path'])) {
                Storage::disk('local')->putFileAs('showcase/resumes', new File($resumeAsset), 'william-galas-initial.pdf');
            }
        }

        $content = [
            ['profile', 'profile', [
                'title' => 'William Galas',
                'role' => 'Software Developer · Systems Architecture',
                'summary' => 'Exploring agentic development',
                'body' => 'I build full-stack applications and design backend systems. I’m curious about where coding agents fit into the work.',
                'contact_url' => 'https://lzrk.io/#contact',
            ]],
            ['availability', 'availability', [
                'title' => 'Availability',
                'summary' => 'Open to full-time, freelance, and contract work',
            ]],
            ['resume', 'resume', $resume],
            ['work', 'pyesio', [
                'title' => 'Pyesio',
                'summary' => 'Stock and sales for hardware stores',
                'body' => 'Pyesio is a store workspace that brings products, stock, sales, and daily numbers together for hardware businesses.',
                'url' => 'https://wgalas.lzrk.io/',
                'sort_order' => 10,
            ]],
            ['work', 'arawtala', [
                'title' => 'Arawtala',
                'summary' => 'Workspace for solar businesses',
                'body' => 'Arawtala gives teams a shared workspace and one account for their solar business modules.',
                'url' => 'https://solar.lzrk.io/',
                'sort_order' => 20,
            ]],
            ['work', 'patakder', [
                'title' => 'Patakder',
                'summary' => 'Studio workspace',
                'body' => 'Patakder is a studio workspace. Its public page previews the Acacia Residence dollhouse view.',
                'url' => 'https://patakder.lzrk.io/',
                'sort_order' => 30,
            ]],
            ['work', 'learning-management-system', [
                'title' => 'Learning Management System',
                'summary' => 'Core architecture and AI search',
                'role' => 'Core Architect',
                'body' => 'I chose PostgreSQL with pgvector to support AI search across course content. Keeping vector storage and retrieval in PostgreSQL simplified the infrastructure needed to run the feature. The platform also supports course management, assessments, and learning analytics.',
                'url' => 'https://lzrk.io/#work',
                'sort_order' => 40,
            ]],
            ['work', 'campus-management-system', [
                'title' => 'Campus Management System',
                'summary' => 'Core architecture for campus management software',
                'role' => 'Core Architect',
                'body' => 'I served as core architect for the Campus Management System.',
                'sort_order' => 50,
            ]],
            ['note', 'working-with-coding-agents', [
                'title' => 'How I work with coding agents',
                'summary' => 'My workflow for delegating small changes and checking them before merging.',
                'category' => 'agentic-development',
                'body' => 'I use coding agents for bug fixes and small features. I give the agent a focused task, review the diff, run the tests, and try the affected workflow myself before merging. I’m exploring where this workflow fits into the way I build software.',
            ]],
            ['award', 'provincial-skills-gold-2019', [
                'title' => '2019 gold medal in IT Network Administration',
                'summary' => 'The provincial gold medal earned me a place representing Tarlac at the Regional Skills Competition.',
                'url' => 'https://news.amaes.edu.ph/2019/04/ama-student-to-represent-tarlac-in-2019.html',
            ]],
        ];

        foreach ($content as [$kind, $slug, $payload]) {
            DB::transaction(function () use ($kind, $slug, $payload, $publisher): void {
                $entry = ContentEntry::query()->firstOrCreate(['kind' => $kind, 'slug' => $slug], ['draft' => $payload]);

                if ($entry->wasRecentlyCreated) {
                    $publisher->publish($entry);

                    if ($kind === 'note' && $publisher->pinnedNoteId() === null) {
                        $publisher->pin($entry);
                    }
                }
            });
        }
    }
}
