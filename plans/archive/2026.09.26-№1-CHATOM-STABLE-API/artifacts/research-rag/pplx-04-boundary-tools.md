# pplx-04 — perplexity search, 2026-09-26

**Query:** PHP monorepo 2026: tools to enforce package/layer boundaries — deptrac (deptrac/deptrac) status, shipmonk/composer-dependency-analyser, Pest arch plugin; which is maintained and recommended for Laravel package monorepos

**Answer (verbatim):**

```
"Tool","Status checked","Best at","Fit for package boundaries"
"deptrac/deptrac","Active; Packagist shows version 4.7.2 released September 15, 2026. Its docs say it is in active development and requires PHP 8.2 to run. packagist+1","Defining layers, allowed dependencies, violations, and architecture diagrams. deptrac.github","Best fit when you need explicit, enforceable dependency rules between packages or layers."
"shipmonk/composer-dependency-analyser","Current Packagist data shows version 1.8.4, last updated September 11, 2026; the repository’s listed latest release is 1.8.2 from December 2024, so release metadata appears inconsistent. packagist+2","Detecting unused, shadow, and misplaced Composer dependencies by scanning paths from composer.json. github","Useful alongside a boundary tool, but it checks whether dependencies are declared and used—not whether package A is permitted to depend on package B."
"Pest Arch (pestphp/pest-plugin-arch)","Packagist shows version 5.0.0; Pest 5.2.1 was published September 17, 2026. Pest 5 requires PHP 8.4+. packagist+1","Architecture assertions in the normal test suite: namespace usage rules, toOnlyBeUsedIn(), toOnlyUse(), and Laravel conventions. pestphp","Good for simple, close-to-code rules and quick feedback; less suitable as the sole tool for a larger package dependency graph."
```

Примечание: метаданные shipmonk противоречивы в самом ответе — [VERIFY] на packagist.org.
