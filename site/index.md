# Stratum

Stratum is a storage-aware backup and recovery platform. This is the placeholder home
page for the documentation site; full content lands in later tasks.

## How the pipeline fits together

```mermaid
flowchart LR
  A[Discover] --> B[Classify]
  B --> C[Plan]
  C --> D[Backup]
  D --> E[Verify]
  E --> F[Recovery Score]
```