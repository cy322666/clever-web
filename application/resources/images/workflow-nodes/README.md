# Original approved artwork

`duotone-approved.png` preserves the previous approved artwork as source material.
Generated sprites are not shipped with the application.

The current editor renders inline outline SVGs from `resources/svg/workflow-nodes`
through `workflow-node-icon.blade.php`. It uses one opaque color per node, hides
duotone backing fills, and keeps the entity and operation cues distinct.
No raster atlas, external sprite, SVG mask or image filter is loaded by the nodes.
The JavaScript node retains its `JS` lettermark. Node backgrounds stay neutral.

To regenerate a sprite with PHP GD under `storage/app/workflow-artwork`:

```sh
php scripts/build-workflow-approved-glyphs.php
```
