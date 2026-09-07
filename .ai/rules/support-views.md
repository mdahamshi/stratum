---
paths:
  - 'app/Support/**,resources/views/**/*.blade.php'
---

# Support Views

## Byte formatting: use ByteSize value object, binary base-1024, null≠zero
All byte/size rendering uses App\Support\ByteSize: `ByteSize::from($bytes)->toHuman()`. Binary base-1024 ladder: B→KB→MB→GB→TB→PB; promotes at ≥1024 in current unit. Precision: 1 decimal KB, 2 decimals MB+ (trailing zeros stripped). Null and zero are NEVER collapsed: toHuman() returns null for null input (caller decides rendering — use toNullableHuman() which returns '—' in UI); zero renders '0 B'. Negative inputs clamped to 0. Do not inline fixed-GB formatting or put format methods on models. Future consumers (Phase 3 manifest, CLI) reuse this same helper.
