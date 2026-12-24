# Public booking-form bundle source

The plugin ships the readable public-form source, the reproducibly generated minified bundle, and each constituent source file.

Build from this directory with Node.js 18 or later and PHP CLI:

```sh
npm ci
npm run build:public
npm run check:public
```

The checked-in lockfile pins Prettier and Terser. The generator runs the PHP loader with ABSPATH defined and formats/minifies its deterministic local concatenation. It does not start WordPress or contact an external service. The readable output is `tzsemform-public.src.js` and the minified output is `../tzsemform-public.js`; do not edit either generated file directly.

The independently written form-model data projection is `../tzsem-form-json.js`. It preserves the builder's enumerable configuration defaults and own edits, and uses native JSON.stringify. The historical serializer is not shipped. See the plugin's `THIRD-PARTY-NOTICES.txt` and `UPSTREAM.txt` for attribution and historical provenance.
