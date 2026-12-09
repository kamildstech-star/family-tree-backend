# How the two repositories run as one app

- [family-tree-backend](https://github.com/kamildstech-star/family-tree-backend): Laravel, authentication and authorization, MySQL migrations and persistence, private media, and the Inertia entry view.
- [family-tree-frontend](https://github.com/kamildstech-star/family-tree-frontend): Vue 3/TypeScript pages, project design components, Tailwind and the Family Chart adapter.

Both repositories intentionally contain no real names, family photos, database backups or credentials. App accounts and family member profiles are separate.

The repositories do not run as two independent websites. Laravel sends Inertia page props. In development Vite serves Vue modules; in a release Laravel serves them from `public/build`. Forms and any JSON requests use the same Laravel session, authorization and CSRF protection. No bearer token or cross-origin API configuration is required. Keep the two source revisions together in a release record.

## Development with Vite

Clone both repositories next to each other and run Laravel at `http://127.0.0.1:8000`. In the frontend checkout run `npm ci`, then `npm run dev`; leave both processes running and open Laravel's URL. Vite serves assets from loopback port 5173, not an independent app. It automatically writes the backend's ignored `public/hot` file. No production build or frontend `.env` is needed. See the [frontend setup](https://github.com/kamildstech-star/family-tree-frontend#local-development-without-a-build) for different checkout paths and stale marker cleanup.

## Release asset build

Stop Vite, then run from the backend clone:

```bash
bash scripts/build-frontend.sh ../family-tree-frontend
```

The script uses the committed frontend dependency lockfile, checks the Vite entry manifest and installs the build into Laravel's public directory. Rebuild after Vue changes, then open the Laravel application. The standalone frontend build alone is not an authenticated application or a substitute for end-to-end tests.
