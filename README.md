# The Morning Brief

Holding site for [The Morning Brief](https://niklouch.com), a private daily news programme.

Work happens on `development`. A pull request into `main` is what publishes. Merging that pull request uploads `site/` to one Hostinger folder under `public_html/projects/`.

## Local preview

```bash
python3 -m http.server 43187 --bind 127.0.0.1 --directory site
```

Then open `http://127.0.0.1:43187/`.
