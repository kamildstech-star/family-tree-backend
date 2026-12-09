# Implementation and release checklist

This file records the evidence for each gate; a feature is not complete just because its screen renders.

| Gate | Evidence required |
| --- | --- |
| F-01 English private shell | Real login/logout, no public signup, authorized dashboard, responsive sidebar |
| F-02 Canonical profiles | Create, view, version-check edit, same-name people stay distinct |
| F-03 Life dates | Exact, partial, approximate and unknown facts round trip |
| F-04 Relative actions | Explicit parent roles, guided grandfather, child/sibling choices, cycle and concurrency checks |
| F-05 Partnerships | Multiple partners; no automatic changes to child parentage |
| F-06 Directory | Selected existing elders, custom titles and order, separate branch roots |
| F-07 Chart | Family Chart opens the right root; pan/zoom/fit, lifecycle and graph limits checked |
| F-08 Alternative views | Tree, Grid and List agree on root, scope, branch people and context |
| F-09 Private media | Staging, real attachment, failed replacement recovery, access and backup checks |
| F-10 Account roles | Admin, Editor and Viewer; forged requests denied and active status enforced |
| F-11 Archive and activity | Structural placeholders, restore without reconnecting elders, meaningful audit history |
| F-12 Release | Pinned pair of builds, actual MySQL verification, permissions, backup/restore and rollback handoff |

Development uses synthetic data only. Application release, invitation delivery, live family data, and production hosting are separate decisions.
