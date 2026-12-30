<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Advertiser;
use App\Models\BlogCatgories;
use App\Models\Category;
use App\Models\Job;
use App\Models\Location;
use App\Models\Scholarship;
use App\Services\JobSearchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UserJobController extends Controller
{
    /**
     * SQL expression counting distinct (position, advertiser_id) pairs.
     *
     * MySQL accepts a multi-column COUNT(DISTINCT a, b); SQLite — which the test
     * suite runs on — does not, so there the pair is concatenated with a separator.
     * Both forms exclude rows with a NULL member, so the counts match.
     */
    private static function dedupedJobCount(string $alias = ''): string
    {
        $expression = DB::connection()->getDriverName() === 'sqlite'
            ? "COUNT(DISTINCT position || '~' || advertiser_id)"
            : 'COUNT(DISTINCT position, advertiser_id)';

        return $alias === '' ? $expression : "{$expression} as {$alias}";
    }

    /**
     * Display home page with search-focused functionality (Indeed-style).
     * Only provides locations for the search form and basic stats.
     */
    public function index()
    {
        // Use DB::table â€” returns plain stdClass, ~10Ã— smaller serialized than Eloquent models.
        // Avoids "MySQL server has gone away" when storing in DB cache (max_allowed_packet).
        $locations = Cache::remember('home.locations', 600, function () {
            return DB::table('locations')->select('name')->distinct()->orderBy('name')->get();
        });

        // Use deduped active count so the "200,034+ OPEN JOBS" stat matches
        // what users get when they sum the deduped category page totals.
        $stats = Cache::remember('home.stats', 600, function () {
            return [
                'total_jobs' => (int) DB::table('jobs')
                    ->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))
                    ->selectRaw(self::dedupedJobCount('c'))
                    ->value('c'),
                'total_categories' => Category::count(),
                'total_locations' => Location::count(),
                // Distinct countries, not location rows — "London" and "United Kingdom"
                // are two locations but one country.
                'total_countries' => DB::table('locations')
                    ->whereNotNull('country')
                    ->where('country', '!=', '')
                    ->distinct()
                    ->count('country'),
                'total_companies' => Advertiser::whereHas('jobs', fn ($q) => $q->active())->count(),
            ];
        });

        $trendingKeywords = Cache::remember('home.trendingKeywords', 600, function () {
            return Job::vacancy()->select('position')
                ->whereNotNull('position')
                ->where('position', '!=', '')
                ->groupBy('position')
                ->orderByRaw('COUNT(*) DESC')
                ->limit(6)
                ->pluck('position');
        });

        // Count deduped active jobs per category — same (position, advertiser_id) dedupe the
        // category page uses, so the homepage card count matches the category page hero.
        // Without this, Jobg8's one-row-per-ZIP imports inflate the homepage count.
        $categories = Cache::remember('home.topCategories', 600, function () {
            return Category::query()
                ->select(['id', 'name', 'slug'])
                ->selectSub(
                    DB::table('jobs')
                        ->selectRaw(self::dedupedJobCount())
                        ->whereColumn('category_id', 'categories.id')
                        ->where(function ($q) {
                            $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                        }),
                    'jobs_count'
                )
                ->orderByDesc('jobs_count')
                ->take(8)
                ->get();
        });

        // Latest career-advice blog posts for the homepage section above the FAQ
        $careerPosts = Cache::remember('home.careerPosts', 600, function () {
            return \App\Models\Blog::with(['category', 'authorProfile'])
                ->where(function ($q) {
                    $q->where('status', 'published')->orWhereNull('status');
                })
                ->latest('published_at')
                ->take(6)
                ->get();
        });

        // Newest scholarships for the section under the latest jobs. The body is
        // left out of the select: the cards only show the summary fields.
        $latestScholarships = Cache::remember('home.scholarships', 600, function () {
            return Scholarship::query()
                ->published()
                ->select(['id', 'title', 'slug', 'provider', 'country', 'study_level', 'funding_type', 'award_value', 'deadline', 'deadline_note', 'featured_image', 'is_featured', 'published_at'])
                // Open deadlines first (soonest closing at the top); closed
                // scholarships only fill leftover slots, never lead the section.
                ->orderByRaw('CASE WHEN deadline IS NULL OR deadline >= ? THEN 0 ELSE 1 END', [today()->toDateString()])
                ->orderByRaw('deadline IS NULL')
                ->orderBy('deadline')
                ->orderByDesc('is_featured')
                ->take(6)
                ->get();
        });

        // Latest openings for the homepage grid under the hero (4 per row x 2 rows).
        // Real vacancies come before portal round-ups, so the grid shows actual openings first.
        // Only the columns the card renders are selected — keeps the cached payload small.
        $featuredJobs = Cache::remember('home.featuredJobs', 60, function () {
            return Job::active()->select(['id', 'position', 'employment_type', 'listing_type', 'created_at', 'advertiser_id', 'location_id', 'category_id'])
                ->orderByRaw('CASE WHEN listing_type = ? THEN 0 ELSE 1 END', [Job::LISTING_VACANCY])
                ->with([
                    'advertiser:id,name,logo',
                    'location:id,name,area',
                    'category:id,name,slug',
                ])
                ->orderByDesc('id')
                ->take(8)
                ->get();
        });

        return view('user.index', [
            'locations' => $locations,
            'stats' => $stats,
            'trendingKeywords' => $trendingKeywords,
            'categories' => $categories,
            'careerPosts' => $careerPosts,
            'featuredJobs' => $featuredJobs,
            'latestScholarships' => $latestScholarships,
        ]);
    }

    public function showAllJobs(Request $request, JobSearchService $searchService)
    {
        // ─── Anonymous full-page HTML cache ──────────────────────────────────
        // The dedupe+filter query on 55k+ jobs takes 30-45s on this shared host
        // (server load is consistently 14+). Cache the rendered HTML per URL
        // for 10 minutes so only one request per filter combo per 10min ever
        // hits the DB. Logged-in users get fresh markup so dashboard state is
        // never cached.
        //
        // Only the plain board and its first pages are cached. Keying on every
        // query string let crawlers write a 200 KB file per URL, which filled
        // the 50 GB disk in under a day and took the whole site down.
        $cacheKey = null;
        $cacheablePage = array_keys($request->query()) === [] || (array_keys($request->query()) === ['page'] && (int) $request->query('page') <= 5);

        if (! auth()->check() && $request->isMethod('GET') && $cacheablePage) {
            $cacheKey = 'page.jobs.v2.'.md5($request->fullUrl());
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return response($cached, 200)
                    ->header('Content-Type', 'text/html; charset=UTF-8')
                    ->header('X-Page-Cache', 'HIT');
            }
        }

        $result = $searchService->search($request, 12);

        // DB::table returns lightweight stdClass â€” same property access ($loc->name), same
        // Collection methods (->where, ->pluck, ->values) â€” but a fraction of Eloquent's bytes.
        $uniqueLocations = Cache::remember('jobs.uniqueLocations', 600, function () {
            return DB::table('locations')->select('name')->distinct()->orderBy('name')->get();
        });
        $uniqueAreas = Cache::remember('jobs.uniqueAreas', 600, function () {
            return DB::table('locations')
                ->select('name', 'area')
                ->whereNotNull('area')
                ->orderBy('area')
                ->get();
        });
        $uniquePostalCodes = Cache::remember('jobs.uniquePostalCodes', 600, function () {
            return DB::table('locations')
                ->select('name', 'area', 'postal_code')
                ->whereNotNull('postal_code')
                ->orderBy('postal_code')
                ->get();
        });

        // Deduped active count — same dedupe the search service applies so the
        // /jobs page hero number matches the actual paginator total.
        $heroStats = Cache::remember('jobs.heroStats', 600, function () {
            return [
                'total_jobs' => (int) DB::table('jobs')
                    ->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))
                    ->selectRaw(self::dedupedJobCount('c'))
                    ->value('c'),
                'total_companies' => Advertiser::whereHas('jobs', fn ($q) => $q->active())->count(),
                'total_locations' => Location::select('name')->distinct()->count('name'),
            ];
        });
        // Deduped active count — matches the category page hero so the /jobs sidebar
        // count is consistent with what users see when they click into a category.
        $topCategories = Cache::remember('jobs.topCategories', 600, function () {
            return Category::query()
                ->select(['id', 'name', 'slug'])
                ->selectSub(
                    DB::table('jobs')
                        ->selectRaw(self::dedupedJobCount())
                        ->whereColumn('category_id', 'categories.id')
                        ->where(function ($q) {
                            $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                        }),
                    'jobs_count'
                )
                ->orderByDesc('jobs_count')
                ->take(8)
                ->get();
        });
        $topStates = Cache::remember('jobs.topStates', 600, function () {
            return DB::table('jobs')
                ->join('locations', 'jobs.location_id', '=', 'locations.id')
                ->select('locations.name', DB::raw('COUNT(jobs.id) as job_count'))
                ->groupBy('locations.name')
                ->orderByDesc('job_count')
                ->take(10)
                ->get();
        });

        // Top skills/keywords across all jobs — built from seo_keywords column.
        // Falls back to a curated list when the DB is fresh (no jobs imported yet).
        $topSkills = Cache::remember('jobs.topSkills', 600, function () {
            $raw = DB::table('jobs')
                ->whereNotNull('seo_keywords')
                ->where('seo_keywords', '!=', '')
                ->pluck('seo_keywords');

            $counts = [];
            foreach ($raw as $csv) {
                foreach (explode(',', (string) $csv) as $skill) {
                    $s = trim($skill);
                    if ($s === '') {
                        continue;
                    }
                    $counts[$s] = ($counts[$s] ?? 0) + 1;
                }
            }
            arsort($counts);
            $top = array_slice(array_keys($counts), 0, 16);

            // Fallback list — popular searches that match the keyword dictionary
            if (empty($top)) {
                $top = ['Remote', 'JavaScript', 'Python', 'React', 'Node.js', 'AWS',
                    'SEO', 'CDL', 'RN', 'Customer Service', 'Marketing', 'SQL',
                    'Project Management', 'Agile', 'Salesforce', 'Adobe Photoshop'];
            }

            return $top;
        });

        $activeJobs = fn ($q) => $q->where(fn ($status) => $status->where('jobs.status', 'active')->orWhereNull('jobs.status'));

        $filterCategories = Cache::remember('jobs.filterCategories', 600, function () use ($activeJobs) {
            return DB::table('jobs')
                ->join('categories', 'jobs.category_id', '=', 'categories.id')
                ->tap($activeJobs)
                ->select('categories.name', 'categories.slug', DB::raw('COUNT(jobs.id) as job_count'))
                ->groupBy('categories.name', 'categories.slug')
                ->orderByDesc('job_count')
                ->take(20)
                ->get();
        });

        $filterLocations = Cache::remember('jobs.filterLocations', 600, function () use ($activeJobs) {
            return DB::table('jobs')
                ->join('locations', 'jobs.location_id', '=', 'locations.id')
                ->tap($activeJobs)
                ->select('locations.name', DB::raw('COUNT(jobs.id) as job_count'))
                ->groupBy('locations.name')
                ->orderByDesc('job_count')
                ->take(20)
                ->get();
        });

        $employmentCounts = Cache::remember('jobs.employmentCounts', 600, function () use ($activeJobs) {
            $rows = DB::table('jobs')
                ->tap($activeJobs)
                ->whereNotNull('employment_type')
                ->select('employment_type', DB::raw('COUNT(*) as job_count'))
                ->groupBy('employment_type')
                ->pluck('job_count', 'employment_type');

            return collect(['Full-time', 'Part-time', 'Contract', 'Internship', 'Apprenticeship'])
                ->mapWithKeys(fn ($label) => [$label => $rows->filter(fn ($count, $type) => stripos($type, $label) !== false)->sum()])
                ->filter();
        });

        $typeCounts = Cache::remember('jobs.typeCounts', 600, function () use ($activeJobs) {
            return DB::table('jobs')
                ->tap($activeJobs)
                ->select('listing_type', DB::raw('COUNT(*) as job_count'))
                ->groupBy('listing_type')
                ->pluck('job_count', 'listing_type');
        });

        $latestGuides = Cache::remember('jobs.latestGuides', 600, function () {
            return \App\Models\Blog::query()
                ->where('status', 'published')
                ->where('noindex', false)
                ->latest('published_at')
                ->take(4)
                ->get(['title', 'slug', 'excerpt']);
        });

        $html = view('user.jobs-listings', array_merge($result, [
            'uniqueLocations' => $uniqueLocations,
            'uniqueAreas' => $uniqueAreas,
            'uniquePostalCodes' => $uniquePostalCodes,
            'heroStats' => $heroStats,
            'topCategories' => $topCategories,
            'topStates' => $topStates,
            'topSkills' => $topSkills,
            'filterCategories' => $filterCategories,
            'filterLocations' => $filterLocations,
            'typeCounts' => $typeCounts,
            'employmentCounts' => $employmentCounts,
            'latestGuides' => $latestGuides,
        ]))->render();

        if ($cacheKey !== null) {
            Cache::put($cacheKey, $html, 60);
        }

        return response($html, 200)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('X-Page-Cache', 'MISS');
    }

    public function showJob(Job $job)
    {
        // Eager load only necessary relationships
        $job->load(['category', 'advertiser', 'location']);

        $relatedJobs = $this->getRelatedJobs($job);

        return view('user.job-detail', compact('job', 'relatedJobs'));
    }

    private function getRelatedJobs(Job $job)
    {
        // Dedupe by (position, advertiser_id) so "Similar Jobs" shows variety, not 6 copies
        // of the same role with different ZIP codes (Jobg8 imports one row per ZIP).
        // Use a subquery (not pluck→whereIn) so IDs never become bound parameters — at 55k+
        // jobs the placeholder list otherwise exceeded MySQL's 65,535 limit (HY000/1390).
        $dedupedSub = DB::table('jobs')
            ->select(DB::raw('MAX(id) as id'))
            ->where('id', '!=', $job->id)
            ->where(function ($q) {
                $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
            })
            ->where(function ($q) use ($job) {
                if ($job->category_id) {
                    $q->orWhere('category_id', $job->category_id);
                }
                if ($job->location_id) {
                    $q->orWhere('location_id', $job->location_id);
                }
            })
            ->where('position', '!=', $job->position)
            ->groupBy('position', 'advertiser_id');

        return Job::with(['advertiser', 'location', 'category'])
            ->whereIn('id', $dedupedSub)
            ->latest()
            ->take(6)
            ->get();
    }

    /**
     * Resolve a job by a generated slug (position + location) without requiring a slug column.
     *
     * Strategy: filter candidates by the FIRST few distinctive slug tokens (job title leading words),
     * then exact-match the generated slug. Iterating EVERY token used to 404 long slugs whose middle
     * tokens (salary numbers like "200000-500000-per-week" from Jobg8) don't appear in the position
     * text. We also skip very short (<3 chars), purely numeric, and common stopword tokens because
     * they're noise — "200000" or "the" never narrows the candidate set meaningfully.
     */
    public function showJobBySlug($slug)
    {
        $slug = trim($slug);

        $stopwords = ['for', 'and', 'the', 'per', 'week', 'hour', 'year', 'with', 'from', 'usa'];

        $tokens = array_values(array_filter(
            explode('-', $slug),
            fn ($w) => strlen($w) >= 3 && ! ctype_digit($w) && ! in_array($w, $stopwords, true)
        ));

        // 3–4 leading tokens is usually enough to narrow the candidate set to a few hundred rows
        // while still leaving room for the exact slug match to find the right one.
        $priorityTokens = array_slice($tokens, 0, 4);

        $query = Job::with(['category', 'advertiser', 'location']);

        foreach ($priorityTokens as $w) {
            $query->where(function ($q) use ($w) {
                $q->whereRaw(self::withoutSlugPunctuation('position').' like ?', ["%{$w}%"])
                    ->orWhereHas('location', function ($sub) use ($w) {
                        $sub->whereRaw(self::withoutSlugPunctuation('name').' like ?', ["%{$w}%"])
                            ->orWhereRaw(self::withoutSlugPunctuation('area').' like ?', ["%{$w}%"]);
                    });
            });
        }

        $candidates = $query->limit(200)->get();

        foreach ($candidates as $job) {
            $generated = \Illuminate\Support\Str::slug($job->position.'-'.($job->location->name ?? ''));
            if ($generated === $slug) {
                $relatedJobs = $this->getRelatedJobs($job);

                return view('user.job-detail', compact('job', 'relatedJobs'));
            }
        }

        abort(404);
    }

    /**
     * Str::slug deletes punctuation instead of splitting on it, so "CI/CD"
     * becomes the token "cicd" and "Node.js" becomes "nodejs". Looking those
     * tokens up against the untouched column excludes the very row that
     * produced the slug, and the job 404s while its URL stays in the sitemap.
     * Stripping the same characters in SQL keeps the candidate filter in step
     * with the slug; the exact Str::slug comparison still decides the match,
     * so a looser filter cannot return a wrong job.
     *
     * Only ever called with a hardcoded column name.
     */
    private static function withoutSlugPunctuation(string $column): string
    {
        $expression = $column;

        foreach (["'.'", "'/'", "'&'", "'+'", "''''"] as $character) {
            $expression = "REPLACE({$expression}, {$character}, '')";
        }

        return $expression;
    }

    public function categories(Request $request)
    {
        // Deduped active count per category — matches the count users see when they
        // click into the category page hero (which uses MAX(id) GROUP BY position, advertiser_id).
        $categories = Category::query()
            ->select(['id', 'name', 'slug'])
            ->selectSub(
                DB::table('jobs')
                    ->selectRaw(self::dedupedJobCount())
                    ->whereColumn('category_id', 'categories.id')
                    ->where(function ($q) {
                        $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                    }),
                'jobs_count'
            )
            ->orderBy('name')
            ->paginate(12);

        $categories->each(function ($category) {
            $category->active_openings = $category->jobs_count;
        });

        $heroStats = Cache::remember('categoriesPage.heroStats', 600, function () {
            return [
                'total_jobs' => (int) DB::table('jobs')
                    ->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))
                    ->selectRaw(self::dedupedJobCount('c'))
                    ->value('c'),
                'total_categories' => Category::count(),
                'total_companies' => Advertiser::whereHas('jobs', fn ($q) => $q->active())->count(),
                'total_locations' => Location::select('name')->distinct()->count('name'),
            ];
        });

        return view('user.jobs-categories', compact('categories', 'heroStats'));
    }

    public function showByLocation(Request $request, Location $location)
    {
        try {
            // Preserve incoming filters
            $filters = $request->only(['job_type', 'position', 'sort']);

            // Base query for active jobs at this location
            $query = Job::with(['advertiser', 'category'])
                ->where('location_id', $location->id)
                ->where(function ($q) {
                    $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                });

            // Filter by job types (supports single or multiple)
            if ($jobTypes = $request->query('job_type')) {
                if (is_array($jobTypes)) {
                    $query->whereIn('job_type', $jobTypes);
                } else {
                    $query->where('job_type', $jobTypes);
                }
            }

            // Simple position search
            if ($position = $request->position) {
                $query->where('position', 'like', "%{$position}%");
            }

            // Sorting
            switch ($request->sort) {
                case 'oldest':
                    $query->oldest();
                    break;
                case 'position_asc':
                    $query->orderBy('position');
                    break;
                case 'position_desc':
                    $query->orderBy('position', 'desc');
                    break;
                default:
                    $query->latest();
                    break;
            }

            // Dedupe by (position, advertiser_id) — Jobg8 imports one row per ZIP, so the
            // same role shows up 8+ times in a state. Show one card per unique role.
            // Subquery avoids placeholder explosion when the deduped set is large.
            $dedupedSub = (clone $query)
                ->getQuery()
                ->reorder()
                ->select(DB::raw('MAX(jobs.id) as id'))
                ->groupBy('jobs.position', 'jobs.advertiser_id');
            $query->whereIn('jobs.id', $dedupedSub);

            // Paginate and preserve query string
            $jobs = $query->paginate(10)->appends($filters);

            // Sidebar: job types with counts for this location
            $jobTypesList = Job::selectRaw('job_type, COUNT(*) as count')
                ->where('location_id', $location->id)
                ->whereNotNull('job_type')
                ->where(function ($q) {
                    $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                })
                ->groupBy('job_type')
                ->get();

            // Sidebar: other locations (exclude current) with active job counts
            $otherLocations = Location::withCount(['jobs' => function ($q) use ($location) {
                $q->where(function ($q2) {
                    $q2->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                })->where('id', '!=', $location->id);
            }])->orderBy('name')->take(15)->get();

            // Sidebar: categories with counts for this location
            $categories = Category::withCount(['jobs' => function ($q) use ($location) {
                $q->where(function ($q2) {
                    $q2->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                })->where('location_id', $location->id);
            }])->orderBy('name')->get();

            return view('user.location-jobs', compact('jobs', 'location', 'jobTypesList', 'otherLocations', 'categories', 'filters'));
        } catch (\Exception $e) {
            \Log::error('Error in showByLocation: '.$e->getMessage());

            return back()->with('error', 'An error occurred while loading jobs. Please try again.');
        }
    }

    /**
     * Display all locations with job counts.
     * Locations are grouped by name + area so duplicate ZIP entries
     * (e.g. two Huntsville rows for ZIPs 35810 and 35803) collapse into one card.
     */
    public function locations()
    {
        // Pre-aggregate job counts per location_id ONCE (cheap, indexed), then join
        // against locations. This avoids a 10K × 68K LEFT JOIN on every page load.
        // Cache per page so pagination works while keeping everything snappy.
        // Aggregate by STATE only — one card per state ("Jobs in Texas", "Jobs in California", etc.)
        // The locations table stores `name = state` and `area = city`, so we group on locations.name
        // and roll up city counts. Only states with at least one active job are shown.
        $page = request()->input('page', 1);
        $locations = Cache::remember('locationsPage.list.v2.p'.$page, 600, function () {
            $jobCounts = DB::table('jobs')
                ->select('location_id', DB::raw('COUNT(*) as cnt'))
                ->where(function ($q) {
                    $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                })
                ->whereNotNull('location_id')
                ->groupBy('location_id');

            return DB::table('locations')
                ->joinSub($jobCounts, 'jc', 'jc.location_id', '=', 'locations.id')
                ->select(
                    'locations.name',
                    DB::raw('NULL as area'),
                    DB::raw('MIN(locations.id) as id'),
                    DB::raw('SUM(jc.cnt) as jobs_count')
                )
                ->groupBy('locations.name')
                ->orderByDesc('jobs_count')
                ->orderBy('locations.name')
                ->paginate(12);
        });

        // Pool of background images for cards — picked deterministically per card.
        $locationImages = [
            'public/user/images/popular-location-01.jpg',
            'public/user/images/popular-location-02.jpg',
            'public/user/images/popular-location-03.jpg',
            'public/user/images/popular-location-04.jpg',
            'public/user/images/popular-location-05.jpg',
            'public/user/images/popular-location-06.jpg',
            'public/user/images/popular-location-07.jpg',
            'public/user/images/popular-location-08.jpg',
            'public/user/images/popular-location-09.jpg',
        ];
        $defaultImage = $locationImages[0];

        $heroStats = Cache::remember('locationsPage.heroStats', 600, function () {
            return [
                'total_jobs' => Job::active()->vacancy()->count(),
                'total_locations' => Location::count(),
                'total_states' => Location::select('name')->distinct()->count('name'),
                'total_companies' => Advertiser::whereHas('jobs', fn ($q) => $q->active()->vacancy())->count(),
            ];
        });

        // location_id carries the canonical /location/{id} page for each name, so
        // the cards can link there instead of at a filtered /search?location= URL
        // that is noindex. Names repeat across rows, so take the lowest id.
        $topStates = Cache::remember('locationsPage.topStates.v2', 600, function () {
            return DB::table('jobs')
                ->join('locations', 'jobs.location_id', '=', 'locations.id')
                ->select('locations.name', DB::raw('MIN(locations.id) as location_id'), DB::raw('COUNT(jobs.id) as job_count'))
                ->groupBy('locations.name')
                ->orderByDesc('job_count')
                ->take(6)
                ->get();
        });

        return view('user.locations', compact('locations', 'defaultImage', 'locationImages', 'heroStats', 'topStates'));
    }

    public function showCategory(Request $request, $categorySlug)
    {
        $category = Category::where('slug', $categorySlug)->first();

        if (! $category) {
            if (BlogCatgories::where('slug', $categorySlug)->exists()) {
                return redirect()->route('blog.index', ['category' => $categorySlug], 301);
            }

            abort(404);
        }

        $locationFilter = trim((string) $request->input('location', ''));
        $jobTypes = (array) $request->input('job_type', []);
        $jobTypes = array_filter($jobTypes, fn ($v) => is_string($v) && $v !== '');
        $sort = $request->input('sort', 'latest');

        // Dedupe by (position, advertiser_id) — Jobg8 imports one row per ZIP, so a single
        // role multiplies into 8+ cards in the same category. Show one card per unique role.
        // Filters get applied INSIDE the subquery so dedupe operates on the filtered set —
        // applying location after dedupe would silently mismatch when the picked MAX(id) ZIP
        // sits in a different state than the user requested.
        $dedupedSub = DB::table('jobs')
            ->select(DB::raw('MAX(id) as id'))
            ->where('category_id', $category->id)
            ->where(function ($q) {
                $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
            });

        if ($locationFilter !== '') {
            $dedupedSub->whereExists(function ($q) use ($locationFilter) {
                $q->select(DB::raw(1))
                    ->from('locations')
                    ->whereColumn('locations.id', 'jobs.location_id')
                    ->where('locations.name', $locationFilter);
            });
        }

        if (! empty($jobTypes)) {
            $dedupedSub->whereIn('job_type', $jobTypes);
        }

        $dedupedSub->groupBy('position', 'advertiser_id');

        $jobsQuery = Job::with(['advertiser', 'location'])
            ->whereIn('id', $dedupedSub);

        match ($sort) {
            'oldest' => $jobsQuery->oldest(),
            'position_asc' => $jobsQuery->orderBy('position'),
            'position_desc' => $jobsQuery->orderBy('position', 'desc'),
            default => $jobsQuery->latest(),
        };

        $jobs = $jobsQuery->paginate(9)->appends($request->query());

        $locations = Location::select('name')
            ->distinct('name')
            ->orderBy('name')
            ->get();

        // Deduped active count for the sidebar — matches the hero count on the same page.
        $categories = Category::query()
            ->select(['id', 'name', 'slug'])
            ->selectSub(
                DB::table('jobs')
                    ->selectRaw(self::dedupedJobCount())
                    ->whereColumn('category_id', 'categories.id')
                    ->where(function ($q) {
                        $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                    }),
                'jobs_count'
            )
            ->orderBy('name')
            ->get();

        return view('user.category-jobs', [
            'jobs' => $jobs,
            'category' => $category,
            'categories' => $categories,
            'locations' => $locations,
        ]);
    }

    public function companies(Request $request)
    {
        $search = trim((string) $request->input('q', ''));
        $sort = $request->input('sort', 'name');

        $query = Advertiser::whereHas('jobs', fn ($q) => $q->active()->vacancy())->withCount(['jobs' => function ($q) {
            $q->where(function ($qq) {
                $qq->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
            });
        }]);

        if ($search !== '') {
            $query->where('name', 'like', '%'.$search.'%');
        }

        switch ($sort) {
            case 'jobs':
                $query->orderByDesc('jobs_count')->orderBy('name');
                break;
            case 'newest':
                $query->orderByDesc('id');
                break;
            default:
                $query->orderBy('name');
        }

        $companies = $query->paginate(12)->withQueryString();

        $stats = [
            'total_companies' => Advertiser::whereHas('jobs', fn ($q) => $q->active()->vacancy())->count(),
            'total_jobs' => Job::active()->count(),
            'hiring_now' => Advertiser::whereHas('jobs', function ($q) {
                $q->where(function ($qq) {
                    $qq->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                });
            })->count(),
        ];

        return view('user.companies', compact('companies', 'stats', 'search', 'sort'));
    }

    /**
     * Display jobs for a specific company/advertiser.
     */
    public function showCompany(Advertiser $advertiser)
    {
        // Dedupe by position — Jobg8 lists the same role under one company across many ZIPs.
        // Subquery keeps the deduped IDs out of bound parameters (placeholder ceiling).
        $dedupedSub = DB::table('jobs')
            ->select(DB::raw('MAX(id) as id'))
            ->where('advertiser_id', $advertiser->id)
            ->where(function ($q) {
                $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
            })
            ->groupBy('position');

        // Get active jobs for this company with pagination
        $jobs = Job::with(['category', 'location'])
            ->whereIn('id', $dedupedSub)
            ->latest()
            ->paginate(10);

        // Get unique locations for the filter
        $locations = Location::select('name')
            ->distinct('name')
            ->orderBy('name')
            ->get();

        // Deduped active count for the sidebar — matches the hero count on the same page.
        $categories = Category::query()
            ->select(['id', 'name', 'slug'])
            ->selectSub(
                DB::table('jobs')
                    ->selectRaw(self::dedupedJobCount())
                    ->whereColumn('category_id', 'categories.id')
                    ->where(function ($q) {
                        $q->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                    }),
                'jobs_count'
            )
            ->orderBy('name')
            ->get();

        return view('user.companies-jobs', [
            'jobs' => $jobs,
            'company' => $advertiser,
            'categories' => $categories,
            'locations' => $locations,
        ]);
    }

    /**
     * Official portals and guides that are stored as job rows but are not
     * vacancies. They are kept off the job list and out of the job counts.
     */
    public function jobPortals(Request $request)
    {
        $country = trim((string) $request->query('country', ''));

        $countries = Location::query()
            ->whereHas('jobs', fn ($q) => $q->active()->resource())
            ->whereNotNull('country')
            ->where('country', '!=', '')
            ->distinct()
            ->orderBy('country')
            ->pluck('country');

        $resources = Job::query()
            ->active()
            ->resource()
            ->with(['location:id,name,country'])
            ->when($country !== '', fn ($q) => $q->whereHas('location', fn ($l) => $l->where('country', $country)))
            ->orderBy('location_id')
            ->orderBy('position')
            ->paginate(30)
            ->withQueryString();

        return view('user.job-portals', compact('resources', 'countries', 'country'));
    }

    public function about_us()
    {
        return view('user.about-us');
    }

    public function contact_us()
    {
        return view('user.contact-us');
    }

    /** Paid resume and CV writing service, with the enquiry form at the foot. */
    public function resumeWriting(): \Illuminate\View\View
    {
        return view('user.resume-writing');
    }

    public function search(Request $request, JobSearchService $searchService)
    {
        $result = $searchService->search($request, 9);

        return view('user.search-results', array_merge($result, [
            'selectedLocation' => $request->location,
            'keywords' => $request->input('keywords') ?? $request->input('position'),
        ]));
    }

    /**
     * Autocomplete suggestions for the global search box.
     * Returns up to 10 grouped suggestions: jobs, categories, locations.
     */
    public function autocomplete(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['suggestions' => []]);
        }

        // Cache identical queries for 30s — type fast = same query repeats
        $cacheKey = 'autocomplete.'.mb_strtolower($q);
        $payload = Cache::remember($cacheKey, 30, function () use ($q) {
            $like = "%{$q}%";
            $suggestions = [];

            // 1) Live job matches — show actual cards (title + company + location), not just a label.
            //    Dedupe by (position, advertiser_id) so the dropdown shows variety, not 6 ZIP copies.
            $dedupeSub = Job::query()
                ->select(DB::raw('MAX(id) as id'))
                ->where('position', 'like', $like)
                ->where(function ($qb) {
                    $qb->where(fn ($status) => $status->where('status', 'active')->orWhereNull('status'))->where('listing_type', 'vacancy');
                })
                ->groupBy('position', 'advertiser_id');

            $jobs = Job::with(['advertiser:id,name', 'location:id,name,area'])
                ->whereIn('id', $dedupeSub)
                ->latest('id')
                ->limit(6)
                ->get(['id', 'position', 'advertiser_id', 'location_id', 'salary_minimum', 'salary_maximum', 'salary_currency']);

            foreach ($jobs as $job) {
                $company = optional($job->advertiser)->name;
                $locName = optional($job->location)->name;
                $locArea = optional($job->location)->area;
                $locLine = trim(implode(' · ', array_filter([$locArea, $locName])));
                $salaryLine = '';
                if ($job->salary_minimum || $job->salary_maximum) {
                    $cur = $job->salary_currency ?: 'USD';
                    $min = $job->salary_minimum ? number_format($job->salary_minimum) : null;
                    $max = $job->salary_maximum ? number_format($job->salary_maximum) : null;
                    $salaryLine = $min && $max
                        ? "{$cur} {$min} – {$max}"
                        : "{$cur} ".($min ?: $max);
                }
                $slug = \Illuminate\Support\Str::slug($job->position.'-'.($locName ?? ''));
                $suggestions[] = [
                    'type' => 'job',
                    'kind' => 'job_card',
                    'icon' => 'briefcase',
                    'label' => $job->position,
                    'company' => $company,
                    'location' => $locLine,
                    'salary' => $salaryLine,
                    'url' => route('jobs.show', $slug),
                ];
            }

            // 2) Categories
            $cats = Category::where('name', 'like', $like)
                ->limit(3)
                ->get(['name', 'slug']);
            foreach ($cats as $cat) {
                $suggestions[] = [
                    'type' => 'category',
                    'icon' => 'tag',
                    'label' => $cat->name,
                    'url' => route('jobs.category', $cat->slug),
                ];
            }

            // 3) Locations
            $locs = Location::where('name', 'like', $like)
                ->orderBy('name')
                ->limit(3)
                ->get(['id', 'name']);
            foreach ($locs as $loc) {
                $suggestions[] = [
                    'type' => 'location',
                    'icon' => 'geo-alt',
                    'label' => $loc->name,
                    'url' => route('jobs.index', ['location' => $loc->name]),
                ];
            }

            return $suggestions;
        });

        return response()->json(['suggestions' => $payload]);
    }
}
