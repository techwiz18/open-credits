# Generic request memo

`RequestCache` stays a set of named, per-fact methods reached through its static
instance. We are not turning it into a generic `remember` / `put` / `invalidate`
memo injected into callers.

## Why this is out of scope

- There is only one real implementation. A swappable adapter would be a seam
  that exists for tests alone, and tests already have `RequestCache::reset()`.
- Changing it means rewiring several money-path modules for no change in what a
  forum or integrator sees. The request itself was rated "Speculative".
- The charge design settled in #54 keeps the price and unlock-count memo behind
  the charge module, which removes the renderer's direct calls without this.
- Invalidation already covers the charge paid state: `invalidate()` drops the
  `ContentCharge` instance that holds it.

Reconsider if a second implementation appears, or if stale-read bugs trace back
to the static instance.

## Prior requests

- #59: "Architecture: turn RequestCache into a deep request memo"
