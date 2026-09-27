# ctx7-03 — context7 query-docs, 2026-09-26

**Library:** `/laravel/docs` (13.x)
**Query:** polymorphic relations custom morph types Relation::enforceMorphMap morphs columns type and id

**Answer (verbatim, выдержка):**

### Define custom polymorphic type mappings with Relation::enforceMorphMap
Source: https://github.com/laravel/docs/blob/13.x/eloquent-relationships.md

Enforces a morph map to use custom alias strings instead of fully qualified class names for polymorphic type columns. Typically called within the boot method of AppServiceProvider or a dedicated service provider.

```php
use Illuminate\Database\Eloquent\Relations\Relation;

Relation::enforceMorphMap([
    'post' => 'App\Models\Post',
    'video' => 'App\Models\Video',
]);
```

### Create polymorphic columns with morphs() / uuidMorphs() / ulidMorphs()
Source: https://github.com/laravel/docs/blob/13.x/migrations.md

`$table->morphs('taggable');` — taggable_type (VARCHAR) + taggable_id; `uuidMorphs` — {column}_id CHAR(36); `ulidMorphs` — {column}_id CHAR(26).

The `imageable_type` column is used by Eloquent to determine which "type" of parent model to return … would contain either `App\Models\Post` or `App\Models\User` (без morph map — FQCN).
