# Changelog

## Unreleased

- Keep each reaction identity's columns and digest on the value.
- Load every admitted target in a summary batch with one count query and one membership query.
- Insert rebuilt reaction counters in one statement.
- Load each reaction summary with one count query and one membership query.
- Treat SQLite boolean values `0`, `1`, `'0'` and `'1'` as inactive or active.
- Extract the reactions module from the development kernel as an independently installable Laravel package.
