<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Job extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'category_id',
        'advertiser_id',
        'location_id',
        'position',
        'description',
        'language',
        'employment_type',
        'work_hours',
        'salary_currency',
        'salary_period',
        'job_type',
        'sell_price',
        'sell_price_currency',
        'revenue_type',
        'salary_minimum',
        'salary_maximum',
        'application_url',
        'dedupe_hash',
        'seo_keywords',
        'meta_description',
        'listing_type',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    /** seo_keywords accessor — split the stored comma-separated string into an array. */
    public function getSeoKeywordsArrayAttribute(): array
    {
        if (! $this->seo_keywords) {
            return [];
        }

        return collect(explode(',', $this->seo_keywords))
            ->map(fn ($k) => trim($k))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Auto-compute dedupe_hash whenever a job is saved.
     * The unique index on this column will reject duplicates at DB level.
     */
    protected static function booted(): void
    {
        static::saving(function (Job $job) {
            $advertiserName = $job->advertiser_id
                ? Advertiser::whereKey($job->advertiser_id)->value('name')
                : null;

            if (str_contains((string) $advertiserName, self::ROUND_UP_ADVERTISER_MARKER)) {
                $job->listing_type = self::LISTING_RESOURCE;
            } elseif (! $job->listing_type) {
                $job->listing_type = self::LISTING_VACANCY;
            }

            $job->dedupe_hash = self::makeDedupeHash(
                $job->position,
                $job->advertiser_id,
                $job->location_id
            );
        });

        // Instantly refresh public-site cache when admin adds/edits/deletes a job
        static::saved(fn () => \App\Support\SiteCache::flush());
        static::deleted(fn () => \App\Support\SiteCache::flush());
    }

    /**
     * Generate the deterministic duplicate-detection hash.
     * Same position + advertiser + location = duplicate.
     * Returns null for jobs without a position (those can't be deduped reliably).
     */
    public static function makeDedupeHash(?string $position, $advertiserId, $locationId): ?string
    {
        $position = trim((string) $position);
        if ($position === '') {
            return null;
        }
        $key = mb_strtolower($position).'|'.($advertiserId ?? '0').'|'.($locationId ?? '0');

        return hash('sha256', $key);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function advertiser()
    {
        return $this->belongsTo(Advertiser::class);
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    // In Location model
    public function area()
    {
        return $this->belongsTo(Area::class);
    }

    public function state()
    {
        return $this->belongsTo(State::class);
    }

    public const ROUND_UP_ADVERTISER_MARKER = '(Aggregated)';

    public const LISTING_VACANCY = 'vacancy';

    public const LISTING_RESOURCE = 'resource';

    /**
     * Whether this page points readers at an official portal rather than
     * describing one vacancy. Such pages stay reachable but are kept out of
     * the search index, the sitemap, the job counts and the job listings.
     */
    public function isResource(): bool
    {
        return $this->listing_type === self::LISTING_RESOURCE;
    }

    public function isRoundUp(): bool
    {
        return $this->isResource();
    }

    /** Category, company and location pages listing fewer open vacancies than this only repeat job cards, so they stay out of the index and carry no ads. */
    public const MIN_INDEXABLE_LISTING_VACANCIES = 3;

    /** Vacancies described in fewer words than this are kept out of the index and carry no ads. */
    public const THIN_DESCRIPTION_WORDS = 150;

    public static function isThinText(?string $description): bool
    {
        return str_word_count(strip_tags((string) $description)) < self::THIN_DESCRIPTION_WORDS;
    }

    /**
     * Whether the description is too short to be worth indexing on its own:
     * AdSense flags pages like this as low-value content.
     */
    public function isThin(): bool
    {
        return self::isThinText($this->description);
    }

    public function scopeVacancy($query)
    {
        return $query->where('jobs.listing_type', self::LISTING_VACANCY);
    }

    public function scopeResource($query)
    {
        return $query->where('jobs.listing_type', self::LISTING_RESOURCE);
    }

    // Scopes and helpers for advanced searching and filtering
    public function scopeActive($query)
    {
        // Active also means not past its own closing date: ExpireOldJobs flips
        // status when expires_at passes, but listings/sitemap must agree even
        // if that cron is not running on the host.
        return $query->where(function ($q) {
            $q->where('jobs.status', 'active')->orWhereNull('jobs.status');
        })->where(function ($q) {
            $q->whereNull('jobs.expires_at')->orWhere('jobs.expires_at', '>=', now());
        });
    }

    public function scopeKeyword($query, $keywords)
    {
        if (empty($keywords)) {
            return $query;
        }
        $terms = preg_split('/\\s+/', $keywords);
        $query->where(function ($q) use ($terms) {
            foreach ($terms as $term) {
                $term = trim($term);
                if ($term === '') {
                    continue;
                }
                $like = '%'.addcslashes($term, '%\\').'%';
                $q->orWhere('position', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhere('seo_keywords', 'like', $like);
                if (\Schema::hasColumn((new self)->getTable(), 'skills')) {
                    $q->orWhere('skills', 'like', $like);
                }
                $q->orWhereHas('advertiser', function ($sub) use ($like) {
                    $sub->where('name', 'like', $like);
                });
                $q->orWhereHas('category', function ($sub) use ($like) {
                    $sub->where('name', 'like', $like);
                });
            }
        });

        return $query;
    }

    public function scopeLocationSearch($query, $location)
    {
        if (! $location) {
            return $query;
        }
        if (is_numeric($location)) {
            return $query->where('location_id', $location);
        }

        return $query->whereHas('location', function ($q) use ($location) {
            $q->where('name', 'like', "%{$location}%")
                ->orWhere('area', 'like', "%{$location}%")
                ->orWhere('postal_code', 'like', "%{$location}%");
        });
    }

    public function scopeSalaryRange($query, $min = null, $max = null)
    {
        if ($min !== null) {
            $query->where(function ($q) use ($min) {
                $q->where('salary_minimum', '>=', $min)
                    ->orWhere('salary_maximum', '>=', $min);
            });
        }
        if ($max !== null) {
            $query->where(function ($q) use ($max) {
                $q->where('salary_maximum', '<=', $max)
                    ->orWhere('salary_minimum', '<=', $max);
            });
        }

        return $query;
    }

    public function scopeFilterJobType($query, $jobType)
    {
        if (! $jobType) {
            return $query;
        }
        if (is_array($jobType)) {
            return $query->whereIn('job_type', $jobType);
        }

        return $query->where('job_type', $jobType);
    }

    public function scopeFilterCategory($query, $category)
    {
        if (! $category) {
            return $query;
        }

        return $query->whereHas('category', function ($q) use ($category) {
            $q->where('slug', $category)->orWhere('name', 'like', "%{$category}%");
        });
    }

    public function scopeExperienceLevel($query, $level)
    {
        if (! $level) {
            return $query;
        }
        if (\Schema::hasColumn((new self)->getTable(), 'experience_level')) {
            return $query->where('experience_level', 'like', "%{$level}%");
        }

        return $query;
    }
}
