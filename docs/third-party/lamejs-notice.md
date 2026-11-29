# Third-party notice: lamejs

Project: Dabing
Repository: klusik/dabing
File: docs/third-party/lamejs-notice.md
Module Type: Third-party software notice
Purpose: Record the provenance and license of the self-hosted MP3 encoder.
Responsibilities: Identify the upstream bundle, local modification, and licenses.
Author: Rudolf Klusal
License: All rights reserved for this notice; the vendored library remains under LGPL-3.0.

Dabing vendors the pure JavaScript MP3 encoder `lame.all.js` as
[`public/assets/lame-all.js`](../../public/assets/lame-all.js). The bundle is
based on the official npm release [`lamejs@1.2.1`](https://www.npmjs.com/package/lamejs/v/1.2.1)
by Alex Zhukov. Its package metadata identifies the license as LGPL-3.0 and the
source repository as [zhuker/lamejs](https://github.com/zhuker/lamejs).

Pinned provenance:

- npm tarball: `https://registry.npmjs.org/lamejs/-/lamejs-1.2.1.tgz`
- npm `gitHead`: `260ecf8a2cf15b97e65442986c5c9149b0be7764`
- Published tarball SHA-1: `0f92d38729213f106d4a19ded20821da7e89c8e4`
- Original upstream `lame.all.js` SHA-256: `026bd88846040f357a937cd85821a48492a362eff0812cda734f23fca55fea3b`
- Upstream package notice: [`lamejs-LICENSE.txt`](lamejs-LICENSE.txt)
- Full LGPL text: [`LGPL-3.0.txt`](LGPL-3.0.txt), copied from the [GNU LGPL v3 text](https://www.gnu.org/licenses/lgpl-3.0.txt)
- Incorporated GPL text: [`GPL-3.0.txt`](GPL-3.0.txt), copied from the [GNU GPL v3 text](https://www.gnu.org/licenses/gpl-3.0.txt)

The application loads this bundle as a separate same-origin script from a
Dedicated Worker. On 2026-11-29 Dabing changed `Mp3Encoder` initialization
to set `gfp.quality` to LAME's highest quality value (0, up from 3).
The corresponding upstream statement is in `src/js/index.js`. The readable
JavaScript bundle includes the modified code and remains under LGPL-3.0.