# pplx-03 — perplexity search, 2026-09-27

**Query:** PHP 8.4 readonly class with-er methods: can __clone modify readonly properties in PHP 8.3/8.4, and PHP 8.5 "clone with" syntax clone($obj, ['prop' => value]) for readonly classes — status and version

**Answer (verbatim, abridged code):**

Yes, with an important distinction: PHP 8.3 introduced a narrow way to update a readonly property during __clone(). PHP 8.5 later added clone($object, [...]), which applies property overrides as part of cloning and works well for “wither” methods.

## PHP 8.3 and 8.4
Inside __clone(), a readonly property can be reinitialized once on the new clone. This lets a class implement a wither, but the reassignment must happen during __clone()—you can’t clone first and then assign to the property in an ordinary method. The original object is unchanged. For a useful wither, the new value must be made available to __clone()—for example, through temporary state or a carefully designed helper.

## PHP 8.5
The “clone with” RFC was implemented for PHP 8.5, released November 20, 2025. The actual syntax is a clone() construct with a property-override array: `return clone($this, ['x' => $x]);`. The clone is created first, __clone() runs if present, and then the overrides are assigned in array order. Ordinary assignment rules still apply.

## Version summary
Use a __clone()-based workaround for 8.3/8.4, and clone($this, [...]) for PHP 8.5+.

Sources:
1. https://wiki.php.net/rfc/readonly_amendments
2. https://wiki.php.net/rfc/clone_with_v2
