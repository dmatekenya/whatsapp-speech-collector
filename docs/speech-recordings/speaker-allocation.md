# Speaker Targeting and Allocation

The aim is to cover the distinct ways Chichewa is spoken in Malawi, not every district. Speakers are
recruited into **language groups**; each group is recruited in a few **catchment districts**; and
each cohort draws on some of those catchments. The numbers live in the `speaker-recruitment` Google
Sheet (tabs `settings`, `lan-groups`, `catchments`, `cohort-plan`, `district-pop-2018`); every count
below is a formula there, so it updates when an input changes. Figures are as of 2026-12-17.

## How many speakers

- Speakers needed = remaining hours ÷ usable hours per speaker, where remaining hours = target
  (500 h) − hours already collected (70 h), and usable hours per speaker = recorded minutes per
  speaker (40) ÷ 60 × share of recorded audio expected to survive QC (95%). A manual adjustment adds
  45 speakers because earlier speakers recorded more than 40 minutes (see the targets page). Result:
  **724 speakers**, half men and half women.
- Cohorts of 100 speakers give 8 cohorts (the last smaller). A drop-out buffer (5%) sets how many to
  recruit; it replaces the earlier ~20%.

## Which groups

Sixteen groups, chosen from two literature reviews (2026-12-16) for distinctiveness. Main sources:
Downing and Mtenje (2017), who distinguish Central, Eastern and Southern Chichewa dialect regions;
the Centre for Language Studies language mapping surveys (2006, 2009); Kishindo, Matiki and
Kayambazinthu on Ngoni and Lomwe language shift; Bickmore and Mkochi on Tonga as a separate tonal
language; Chikaipa (2018) on Nsenga in Mchinji; Kamanga on urban Chibrazi. A group is defined in
one of three ways:

- **First language (8 groups):** speakers whose first language is not Chichewa, recording in
  Chichewa with that language's accent. Closely related languages are merged (Lambya, Ndali and
  Sukwa; Ngonde and Nyakyusa). Ngoni has no group: it is no longer anyone's everyday first language.
- **Rural Chichewa zone (7 groups):** native Chichewa speakers who grew up in a rural area, by
  dialect zone. Districts with no documented difference are merged (for example Blantyre Rural into
  Mang'anja; Balaka, Neno and north Mwanza into the Ngoni area).
- **Urban (1 group):** native Chichewa speakers who grew up in Lilongwe, Blantyre, Zomba or Mzuzu
  city, pooled because no study documents a difference between the cities.

| ID | Group | Basis | Catchment districts | Speakers |
|---|---|---|---|---|
| G01 | Tumbuka | first language | Rumphi, Mzimba, Karonga | 54 |
| G02 | Tonga | first language | Nkhata Bay | 28 |
| G03 | Ngonde-Nyakyusa | first language | Karonga (northern TAs) | 24 |
| G04 | Lambya-Ndali-Sukwa | first language | Chitipa | 26 |
| G05 | Yao | first language | Mangochi, Machinga | 58 |
| G06 | Lomwe | first language | Phalombe, Mulanje | 48 |
| G07 | Sena | first language | Nsanje | 28 |
| G08 | Nsenga (optional) | first language | Mchinji | 20 |
| G09 | Chichewa - Central plateau | rural zone | Lilongwe Rural, Dowa, Ntchisi | 92 |
| G10 | Chichewa - Ngoni area (Cingoni) | rural zone | Ntcheu, Dedza | 58 |
| G11 | Chichewa - Kasungu | rural zone | Kasungu | 42 |
| G12 | Chichewa - Eastern lakeshore | rural zone | Nkhotakota, Salima | 42 |
| G13 | Chichewa - Likoma (optional) | rural zone | Likoma | 20 |
| G14 | Chichewa - Mang'anja | rural zone | Chikwawa, Thyolo | 52 |
| G15 | Chichewa - Upper Shire and Lake Nyanja | rural zone | Zomba Rural, Machinga, Chiradzulu | 58 |
| G16 | Chichewa - urban (cities) | urban | Lilongwe, Blantyre, Zomba, Mzuzu cities | 74 |

## Which group a speaker belongs to

- **Home language first.** A speaker whose first language (spoken at home before school) is not
  Chichewa, and who can still hold a conversation in it, goes to that language's group, wherever
  they grew up; an urban childhood is recorded as a flag.
- **Then childhood place.** A native Chichewa speaker goes to the zone of the district where they
  lived for most of ages 0–12 (primary school location is the practical check), or to the urban
  group if that was one of the four cities.
- **Tribe is metadata only.** The 2018 census records tribe, not language, and the two often
  differ: most ethnic Lomwe and Ngoni now speak Chichewa (or, in Mzimba, Tumbuka) at home.

## Allocation to groups

- Every group first gets a **minimum of 20** (about 10 men and 10 women; enough for roughly 10
  training and 10 test speakers). That uses 320 of the 724.
- The remaining 404 go to the core groups **in proportion to the 2018 population of each group's
  catchment districts** (NSO 2018 census, Table E4 district totals). A district that is a catchment
  for two groups (Karonga, Machinga) is split equally between them. The two optional groups get only
  the minimum, so Mchinji's whole population does not inflate Nsenga.
- Each total is rounded to an even number (equal men and women); any rounding difference goes to
  the largest group.
- An "allocation power" setting (1 = proportional) can be set to 0.5 to share the remainder by the
  square root of population, which narrows the gap between large and small groups.
- **Why this design:** corpora built to cover dialects give regions roughly equal numbers (TIMIT,
  STT4SG-350, the Nationwide Speech Project); corpora meant to represent a language follow
  population (the Spoken Dutch Corpus). This dataset needs both, so a fixed minimum protects small
  groups and population decides the rest. Catchment population was used instead of tribe or
  language counts because it is simple, comes from one official source, and the minimum makes the
  result insensitive to errors in it; DHS language data could replace it later if needed.
- **Known limits:** catchment population counts everyone in the district, not only speakers of the
  group's language; town residents are counted in their district, not in the urban group; the
  population figures are from 2018.

## Allocation to districts

- Each catchment has a **priority**: 1 = main catchment, 2 = backup. A group's speakers are split
  equally across its priority-1 catchments (rounded to even numbers; any difference goes to the
  first one).
- Backups have no quota until switched to priority 1 if the main catchments fall short: Thyolo and
  Chiradzulu for Lomwe (language shift most advanced there), Chikwawa for Sena (Sena and Mang'anja
  mixed), and Chitipa's other first languages (Nyiha/Nyika, Namwanga, Mambwe).

## Cohort planning

- The field team decides which catchments each cohort targets. Each row of the `cohort-plan` tab is
  one catchment in one cohort, with the group and catchment picked from the lists, a lead recruiter
  and the planned number of speakers. A cohort can have several catchments and recruiters.
- The `catchments` tab shows, per district, how many speakers are planned across all cohorts and how
  many remain; a district planned beyond its allocation is highlighted.
- Cohort 2 (proposed): Nkhata Bay (Tonga), Blantyre City and Zomba (urban; whether Zomba city or
  rural Zomba is to be confirmed), and Kasungu.

## Registration fields needed (planned)

Registration should add: recruitment group ID, cohort, home language before school, district (or
city) of childhood (ages 0–12) and whether it was urban or rural, and tribe (metadata only). The
existing `district` field is current residence, which does not decide the group.

## Open checks

To settle with cohort 2 recordings:

- Whether Salima and Ntchisi follow the Eastern (Nkhotakota) or Central tone pattern.
- Whether the Mang'anja and Upper Shire Nyanja zones sound different enough to stay separate.
- A listening test of whether each first-language group's accent can be recognised.
- Whether Lilongwe and Blantyre urban speech differ (the city is recorded, so the group can be split
  later).
- Age profile of Lambya-Ndali-Sukwa and Ngonde speakers (whether younger speakers can be found).
- Whether major towns should join the urban group.
