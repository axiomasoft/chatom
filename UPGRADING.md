# Upgrading

The upgrade guide lives in the documentation: [docs/upgrade.md](docs/upgrade.md). It covers the upgrade to `1.0`
from `0.5.0` and from `1.0.0-rc.1`, and the policy for upgrades within `1.x`. The section for `1.0.0-rc.1` is
generated from the API transition map (`composer docs:upgrade`).

Optional features install as separate Composer and npm packages. All start at `1.0.0` and then evolve independently;
use compatible constraints (`^1.0` Composer, `^1.0.0` npm) and follow the generated rc → 1.0 package instructions.
