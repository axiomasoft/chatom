# P2 final — obligations O2.1–O2.8, carry-in C1–C14, R7 (HEAD da699db3)

Полный прогон V5 (`scripts/t all`, sqlite+pgsql+mysql): exit 0 (3069/3053/3015 passed), `plans/2026.10.10-№1-CHATOM-API-STABILIZATION/artifacts/evidence/P2.20/V5.log`.
Повторный выборочный прогон тестов obligations на sqlite в этой сессии — все green (счётчики ниже). Статус пункта — из plan.py.

## Obligations
| # | пункт | статус пункта | тест | результат |
|:--|:--|:--|:--|:--|
| O2.1 | P2.1, P2.2 | done_with_deviations | SpaceBoundModelsFeasibilityTest, MessageFilesSlotTest | 9 + 6 passed |
| O2.2 | P2.19 | done_with_deviations | acme-badge ImplementersTest (V1: composer test, 21 passed), ImplementerInvocationTest (V2, 5) | green, P2.19/V1–V4 |
| O2.3 | P2.20 | done_with_deviations (D28) | ApiTransitionMapTest | 3 passed, P2.20/V1 |
| O2.4 | P2.6 | done_with_deviations | ModuleActivationTest | 4 passed |
| O2.5 | P2.7 | done_with_deviations | RejectionReasonContractTest | 18 passed |
| O2.6 | P2.10 / P2.14 / P2.16 | done / done_with_deviations / done | SearchSpaceIsolationTest, TwoSpaceChannelIsolationTest, WebhookSecretSpaceIsolationTest, CoreOutboxRelayTest | 5 / 6 / 3 / 3 passed |
| O2.7 | P2.11, P2.12, P2.13 | done | EventPrivacyContractTest, WireParityTest, MentionActorRefTest | 6 / 2 / 6 passed (MentionActorRef: на MySQL порядок ключей JSON — тест сравнивает toEqual) |
| O2.8 | P2.15 | done_with_deviations | TenancySeamsTest | 14 passed |

## Carry-in
| # | пункт | статус | тест / доказательство |
|:--|:--|:--|:--|
| C1, C11, C13, C14, R6, R8, R9 | P2.8 | done_with_deviations | knowledge/p2-lock-model; evidence P2.8; V5 |
| C2 (D22), C5 | P2.11 | done | MessageModerationEventsTest 4 passed |
| C3, C4 | P2.12 | done | golden recovery, VisibilityMatrix (V5 / tests/Golden) |
| C6, C8 | P2.10 | done | SearchSpaceIsolationTest 5 passed |
| C7 (D17), C10, R7 | P2.18 | done_with_deviations | StatefulExtensionStorageTest 23, MessageVisibilityTest 3 passed |
| C9 (D21) | P2.9 | done | packages/forum ForumRankingTest — `scripts/t sqlite -p forum` exit 0 (P2.20/S7) |
| C12 | P2.20 | done_with_deviations | Performance pgsql V3 exit 0, mysql V4 exit 0; планы — C12-pgsql-plans.txt, C12-mysql-plans.txt |

C12: после `status IN (…)` messages не сканируется seq-ом ни на одном движке (history — Index Scan Backward channel_position_unique на pgsql, range по тому же индексу на mysql; unread — Bitmap Index Scan / ref по индексу); Seq Scan только на крошечных таблицах ci-датасета (members/mentions/forum_*). Регресса плана нет, схема и индексы не менялись.

Невыполненных obligations нет.
