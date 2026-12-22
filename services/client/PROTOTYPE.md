# MiFolyo interactive design prototype

An exploratory extension of the six supplied light/dark reference designs. The existing `index.html` client remains the default entry point. The prototype is available at `/prototype.html` and is included in the Vite production build.

## Open locally

No installation is needed for the static preview. From the repository root:

```sh
python3 -m http.server 4173 --bind 127.0.0.1 --directory services/client
```

Open http://127.0.0.1:4173/prototype.html. Alternatively, run `npm ci` and `npm run dev` in `services/client`, then open `/prototype.html` on the Vite server.

## Things to try

1. **Home:** type “laptop” to see suggestions, or select a suggested search. Switch between web search and community search.
2. **Search:** change result categories, open Filters, toggle High Trust, and change sorting. View Page opens an illustrative source preview; Discuss opens its related thread.
3. **Community:** filter communities and switch among Trending, Newest, Following, and Saved. Join a community or save a discussion to populate the personal feeds.
4. **Thread:** toggle a vote, save a discussion, join the community, add a comment, reply to a sample comment, and change comment sorting.
5. **Create:** start a demo discussion in the community overview. It appears in the feed and has its own thread for the current page session.
6. **Everywhere:** toggle light/dark mode, navigate using the floating prototype controls, or use browser Back/Forward. The layouts adapt to phones and tablets.

## Scope and data

- This is a frontend concept, without search, account, or forum API integration.
- Laptop, coffee, and desk/workspace queries have sample results. Unsupported queries and categories show an explanatory empty state.
- Trust badges, sources, reviews, members, timestamps, and activity counts are illustrative. Named publishers have not been evaluated; source previews are not live articles or verified summaries.
- Votes, saves, joined communities, theme, and comments use `mifolyo-demo-*` keys in localStorage. They stay in this browser. A new demo discussion is held in memory and lasts until reload.
- Sign in and Create account explain the intended flow without collecting credentials. Comments are posted locally as `u/You`.
- Sharing copies a URL on the current host; another device needs access to the same hosted prototype.
- Google Fonts supplies DM Sans and Manrope when available; local font fallbacks keep the interface usable offline.

## Design directions to discuss

- Should web results and community answers be blended, or remain separate destinations?
- What evidence and review process should support a trust label?
- Should saving be organized by topic, collection, or community?
- Should every external source have one canonical discussion, or multiple topic-specific threads?
- What helps a new community member feel comfortable posting a first question?
