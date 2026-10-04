# pplx-01 — perplexity search, 2026-09-27

**Query:** Symfony backward compatibility promise: difference between "using" an interface and "implementing" an interface — is adding a method to an interface allowed in a minor version? rules for abstract classes, @internal, @final, and how Symfony handles extending interfaces without BC break (new interfaces, @method annotation)

**Answer (verbatim):**

Yes for using; no for implementing. Under Symfony’s current Backward Compatibility Promise, adding a method to an existing public interface in a minor release is not allowed: it can break every downstream class that implements that interface. Symfony’s documented way to evolve such APIs is to introduce a separate interface or use a staged approach such as @method, rather than silently expanding the existing contract.

## Using vs. implementing

If your code only type-hints against a Symfony interface or calls methods it declares, Symfony guarantees BC for that usage. But if your class implements the interface, Symfony also promises not to break your implementation—so adding a required method would violate that promise. @internal interfaces are excluded: Symfony says they should not be used or implemented.
That distinction explains why “adding a method only affects implementers” does not make it an acceptable minor-version change: implementers are explicitly protected too. Symfony’s contributor rules say adding a method to an existing interface is not allowed.

## Abstract classes

Symfony permits adding a public method to an existing class in a minor release, but there’s an important exception in practice: adding a method can collide with a same-named method in a downstream subclass, potentially with an incompatible signature. Symfony’s BC page flags that risk explicitly.
For abstract classes, the rules are more restrictive when consumers extend them: adding a new method to your subclass is not covered by Symfony’s promise, and changing or adding protected/public abstract-class API can constrain what subclasses may do. The exact contributor table allows adding public methods to Symfony classes, while its footnotes permit certain signature changes only when a class or method is already considered final.

## @internal and @final

- @internal marks code outside the BC promise. Symfony’s guidance is not to depend on or implement it.
- Native final prevents extension or overriding, so applying it to previously extensible API is a BC break.
- Symfony can announce a future restriction with @final since Symfony X.Y. That annotation does not yet treat the class or method as final for BC purposes; it warns users to stop extending or overriding it before the next major version. In that next major release, Symfony can use plain @final or the native final keyword.

## Evolving an interface

A common staged design is to keep the original interface stable and add a new interface for the extra capability. Consumers can check for or type-hint the new interface where needed, while existing implementations of the old interface remain valid.
Another pattern is to document a method on an implementing class with PHPDoc @method while the method is provided through another mechanism—often a trait or magic dispatch. That documents the capability without adding a method to the shared interface. The Symfony BC document fetched here establishes the “don’t add a method” rule, but does not specifically prescribe @method as its official workaround; treat that as a design pattern rather than a Symfony-mandated mechanism.
One nuance: Symfony allows adding a parent interface only if it introduces no methods that were not already present in the child interface. That preserves the existing method contract rather than expanding it.

Sources:
1. https://symfony.com/doc/current/contributing/code/bc.html
