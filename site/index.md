# Storvanta

Storvanta classifies every path on your servers before backing anything up, then proves each restore actually works and scores it - so the number you can trust is verified recovery, not a smaller backup. The full picture: [What is Storvanta](/start/what-is-storvanta).

## How the pipeline fits together

```mermaid
flowchart LR
  A[Discover] --> B[Classify]
  B --> C[Plan]
  C --> D[Backup]
  D --> E[Verify]
  E --> F[Recovery Score]
```

## Start here

- [What is Storvanta](/start/what-is-storvanta)
- [Quick start](/start/quick-start)