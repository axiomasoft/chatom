# P11.5 host-local A/A observations — owner-deferred calibration

Three of the five predeclared experiments completed. The owner deferred experiments 4 and 5 under D27 and requested completion without further long runs. The five-run qualification is not claimed; no local calibration policy has been derived from this incomplete set.

Each completed experiment uses one unchanged working tree, independent PostgreSQL databases, seven balanced pairs of three smoke profiles, warm-up 5 seconds and measurement 20 seconds per side. No completed experiment was repeated.

Host: `{"cpu_model": "Intel(R) Core(TM) i7-14700K", "cpus": 28, "mem_gib": 31.1}`.
Measured-source fingerprint: `96ec467bd319704a2859d98d4e74866ce26f1f7a1d0cb3b7424467f552d35295`.

| Run | Seconds | Profile | Verdict | Median ratio | Delta ms | MAD |
| --- | ---: | --- | --- | ---: | ---: | ---: |
| 1 | 1060 | D-SEND-MANY | PASS | 0.991401 | -0.664 | 0.032491 |
| 1 | 1060 | D-HISTORY | PASS | 1.009678 | 0.402 | 0.018516 |
| 1 | 1060 | D-REACTION-STORM | INCONCLUSIVE | 1.045655 | 16.462 | 0.119980 |
| 2 | 1061 | D-SEND-MANY | PASS | 0.975720 | -0.046 | 0.013673 |
| 2 | 1061 | D-HISTORY | PASS | 0.992409 | -0.377 | 0.007263 |
| 2 | 1061 | D-REACTION-STORM | INCONCLUSIVE | 1.107637 | -3.832 | 0.115111 |
| 3 | 1061 | D-SEND-MANY | PASS | 0.997249 | 0.091 | 0.005984 |
| 3 | 1061 | D-HISTORY | PASS | 0.997662 | 0.132 | 0.014620 |
| 3 | 1061 | D-REACTION-STORM | PASS | 1.014553 | -3.713 | 0.067365 |

Completed experiment verdicts: 0 FAIL, 2 INCONCLUSIVE, 1 PASS. The existing two INCONCLUSIVE experiments already exceed the qualification of at most one; this is retained honestly and is never repaired by rerunning completed experiments.

The owner reported a host reboot during the first incomplete experiment 4. On resume, host identity and the measured-source fingerprint matched and experiments 1–3 were explicitly retained. A subsequent incomplete attempt failed with PostgreSQL recovery; the next attempt captured its server log and reached pair 7 before a PostgreSQL backend terminated with signal 4 (Illegal instruction). The kernel also recorded Machine check hardware errors and an invalid-opcode trap for postgres. A causal diagnosis of the hardware fault is not established, but the current stand cannot complete a series reliably.

Evidence: `checks/calibration-postgres-after-reboot.log` (SIGILL), `checks/kernel-hardware-errors.log`, `checks/calibration.log`, and the preserved interruption/recovery logs. Partial experiments are infrastructure failures, not completed A/A regression verdicts.

Further calibration is optional and operator-local. The owner selected this same host after its hardware errors are resolved if they choose to continue. The test-script timeout repair subsequently changed composer.json; the exact measured version is retained in `measured-composer.json`. To retain experiments 1–3, use an isolated copy of this implementation with that measured Composer file restored and confirm its source fingerprint matches the recorded value before running:

```bash
bash -c 'source scripts/db-test-env.sh && trap db_cleanup EXIT && db_setup && db_use pgsql && PHP84 bash bench/ci/calibrate.sh plans/2026.09.27-№1-CHATOM-RC1/artifacts/P11.5'
```

The helper checks host and source identity before skipping experiments 1–3 and running only 4 and 5. Another host requires a separate artifact directory and five new experiments; completed reports must not be mixed across hosts. Raw measurements remain ignored under var/bench.

No remaining timed run blocks closure of P11.5. Final implementation checks and the owner-authorized deviation are recorded in validation.md and the plan log.
