---
paths:
  - 'app/Services/**,app/Http/Controllers/**,app/Livewire/BackOffice/**'
---

# Livewire Back Office

## Golden rule: money out is security over simplicity
Any code that sends money out (refunds, cash-ins, withdrawals, payouts) must be pessimistic: refuse on any doubt, verify against the provider's records (not only our DB or unauthenticated callbacks), record before sending, never auto-retry an unknown outcome, and test each guard. See OrangeMoneyRefundService.
