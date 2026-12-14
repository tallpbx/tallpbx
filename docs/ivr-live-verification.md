# IVR live SIP verification

The IVR functional checks ran on an isolated local FreeSWITCH instance with its own SQLite databases, SIP and RTP ports, and TallPBX XML Handler. The SIP clients sent real UDP signaling and negotiated RTP telephone events. The lab used FreeSWITCH 1.11.4-dev, build `b791f28d01`, and SIPp 3.7.3. Both Sofia profiles bound to loopback. The external profile used the test tenant's assigned public context, as a tenant-assigned ingress gateway would.

The application routing code was unchanged across the tested commits. The initial positive and negative SIPp runs used `fec059f9f17d6477a0d1dfa83c5779140c9aa5a6`. The supplementary matrix finished on `05fdb3a4077d8c9c607352b1c69ab288c6dea543`. The final runner checks, which also require completed announcement audio, used `bede9721a792b5624b73bce1348e434d7247b5a3`.

## Build provenance

Task 0 of the implementation plan captured the authenticated XML-curl request shape on FreeSWITCH `1.11.5-release` (build `4bd5e80854`) and asked Task 7 to use the same build. The functional matrix below ran on FreeSWITCH `1.11.4-dev` (build `b791f28d01`), which was the isolated lab switch available when the matrix was assembled. The IVR application and the `mod_xml_curl` request contract are the same 1.11 line, so the verdicts below certify `1.11.4-dev` behavior. On 2026-12-14 the maintainer explicitly accepted this `1.11.4-dev` evidence for the v5.5.0 IVR parity claim. The `1.11.5-release` behavior remains unverified; re-run the matrix on that build before making a build-specific claim for it.

## Call verdicts

| Case | Observed result |
| --- | --- |
| Announcement at `2600` | FreeSWITCH played the configured prompt once, reported completed playback with audio samples, and sent SIP BYE. |
| Internal queue selection at `2601` | FreeSWITCH received digit `1` and emitted `member-queue-start` for the exact fixture queue, on the channel correlated to the SIP Call-ID. |
| Wrong digit mapping | After the fixture mapped the same queue to `9`, the same call still answered and delivered digit `1`. No matching queue event arrived. The SIP scenario passed and the runner exited `1` on the event assertion. |
| Inbound queue selection | A call through the tenant's public context reached the IVR. Digit `1` produced a queue join for the same tenant queue. |
| Answered returning bridge | Extension `3201` answered and hung up. The caller heard the source menu greeting again, once. |
| Busy returning bridge | Extension `3201` returned SIP `486 Busy Here`. The caller heard the source menu greeting again, once. |
| Unanswered returning bridge | Extension `3201` rang without answering. FreeSWITCH cancelled the leg after a three-second originate timeout and replayed the source greeting once. A separate diagnostic using a downstream SIP `408` ended with `RECOVERY_ON_TIMER_EXPIRE`. |
| Caller hangs up during bridge | The caller sent BYE after the bridge to `3201` answered. The switch ended the bridge and recorded a single IVR entry. |
| Literal precedence | DTMF `3201` selected the explicit playback option. The switch played the expected file and created no bridge to extension `3201`. |
| Direct dial | DTMF `3202` bridged to the matching registered SIP endpoint and ended after that bridge. |
| Nested back and top | The greeting sequence was root, child, grandchild, child after `*`, grandchild, and root after `#`. |
| Same-name tenant queues | The second tenant's `load_test_moh` queue emitted a different runtime queue name on its own call. |
| Voicemail option | Digit `4` invoked voicemail with the profile, realm, and mailbox `3201` and played the mailbox prompt. |
| Invalid input | Unmapped digit `7` selected the invalid fallback and played its prompt once. |
| No input | With silent RTP and no keypad input, the timeout fallback invoked voicemail with the same three arguments and played the mailbox prompt. |
| General exit | The exit option selected the general exit action and played the configured exit destination once. |
| Stale destination | The option still pointed at a deleted submenu. Digit `5` followed the invalid fallback without entering the deleted submenu. |
| Upgraded unnumbered menu | An inbound route using the saved legacy name reached the stable IVR entry, played the announcement once, and ended with a switch BYE. |

## Commands and artifacts

Run the [functional IVR procedure](load-testing-guide.md#functional-ivr-verification) for the announcement, queue selection, and wrong-mapping control. The local run used the following command and repeated it with `SKIP_SEED=1` after moving the mapping to digit `9`.

```bash
IVR_FLOW=1 PBX_HOST=127.0.0.2 PBX_PORT=15060 LOAD_GENERATOR_IP=127.0.0.1 \
  DOMAIN=127.0.0.2 TENANT=load-test-ivr-local \
  bash load-testing/scripts/pbx-sipp-validate.sh
```

The local artifacts are under `storage/app/load-tests/ivr-local.ChvReX/`. The `verified-positive` and `verified-negative` directories hold the runner summaries, exact SIPp commands, call-correlated events, and signaling traces. The `matrix/` directory holds the supplementary cases, including per-call `command.txt` and `events.jsonl`, responder SIP traces where applicable, `verdicts.txt`, and the application commit. The local `matrix-case.sh` and `bridge-case.sh` scripts reproduce those SIPp invocations with the lab fixtures from `seed-matrix.php`. Raw artifacts stay in the lab.

The relevant repository checks were `./vendor/bin/pest --parallel --processes=3 tests/Feature/Pbx/PbxLoadTestValidationTest.php`, `bash -n load-testing/scripts/pbx-sipp-validate.sh`, and `xmllint --noout load-testing/tools/sipp/uac-ivr-queue.xml`.
