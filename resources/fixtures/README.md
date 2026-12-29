# Synthetic fixtures

These files are labelled test material. They are not news, and fixture mode must not present them as a published edition.

Feed files are named after the source host, for example `news.example.test.xml`. Fixture runs read these files and do not call publisher hosts. Keep fixture hosts under the `.test` domain. Dated items use `fixture-offset` so their publication times stay inside the current edition window. The stale item stays outside the lookback, and the after-cutoff item stays after the cutoff. A fixture run started before its cutoff checks these dates as if the cutoff had arrived.
