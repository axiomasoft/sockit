# Changelog

## Unreleased

- Fail a feed read when hydration hits a missing media resolver or a corrupt stored payload, instead of omitting that post.
- Derive each feed cursor key once, and compare audience expiry on a page against one clock.
- Parse feed candidate timestamps with the UTC zone computed once for the page.
- Compute the surface digest and UTC zone once per feed page.
- Extract the posts module from the development kernel as an independently installable Laravel package.
