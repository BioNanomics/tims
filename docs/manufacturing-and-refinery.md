# Manufacturing tracking and the REFINERY queue (design draft)

Status: proposal, not built. Written 2026-11-14. Tracked in epic #276 (phase issues #277–#295).

## 1. What we need to support

Two connected jobs:

1. **Teams track their own manufacturing.** Every robot has a list of parts to make. Each part moves through process steps on the team's own machines, with assignees, deadlines, time estimates and progress. This should be about as deep as FRCBOM.
2. **Teams queue work for the REFINERY.** The REFINERY is a shared shop with a CNC router and 3D printers used by 10 to 30 teams. A team sends a step (for example "cut this plate on the router") to the REFINERY's queue instead of to its own machine, and REFINERY staff and teams work through that queue together.

Decisions already made:

| Question | Answer |
| --- | --- |
| Who runs REFINERY machines | **Both.** Some jobs are run by REFINERY staff, some by the team's own certified people. This can differ by machine and by job. |
| Where material comes from | **Chosen per job:** REFINERY stock (which can be charged) or material the team supplies. |
| Queue priority | **Staff decide by hand.** First come, first served by default; staff can reorder. |
| What teams submit | **CAD is always required; CAM is optional.** Teams differ in whether they can produce machine-ready code, so the queue needs a "needs CAM" stage that staff can pick up. |
| Where CAD comes from | **Onshape first, upload as a fallback.** Onshape references, pinned to a version, are preferred. Teams on other CAD platforms upload CAD files instead (§3.6). |
| Part drawing | **Optional.** Teams can attach a dimensioned drawing so the REFINERY can check finished parts against it (§3.8). |
| Where CAM comes from | **Stored in TIMS** as versioned files on private storage (§3.7). |
| Material units | **Square inches** for sheet and plate stock (§6.3). |
| Who can submit | **Only teams with an active trust relationship with the REFINERY.** |
| Failed runs | **The REFINERY pays.** Teams pay only for changes they make themselves, such as cancelling or revising a design after material was cut (§7.1). |
| What the REFINERY is in TIMS | **Its own Location**, with staff as members, its own material stock, and trust relationships with teams. |
| Charges | **Both kinds possible, neither required.** Material and machine time can each be charged, configured per REFINERY or machine. |
| Depth of team tracking | **Deep, like FRCBOM.** |
| Scale | 10 to 30 teams. |

## 2. Core idea

One concept, the **process step**, covers both cases. A step is "do X to this part on machine Y." If Y is one of the team's own machines, the step is handled entirely inside the team's Location. If Y is a shared machine at another Location (the REFINERY), the step creates a **job** in that Location's queue.

```
Team Location                                  REFINERY Location
-------------                                  -----------------
Robot (StorageLocation type=robot)
 └─ Subsystem
     └─ Part ── material → Item (team stock)
         ├─ Step 1: CNC router  ─────────────►  Job #142 (queue: Router)
         │          (machine = REFINERY router)   ├─ CAD: pinned Onshape version
         │                                        ├─ CAM file (optional)
         │                                        ├─ material: REFINERY stock or team-supplied
         │                                        ├─ run by: staff or team
         │                                        └─ charges (optional)
         ├─ Step 2: Tap holes   (team drill press)
         └─ Step 3: Anodize     (external vendor)
```

The REFINERY never sees a team's whole BOM, only the jobs sent to it. The team sees its job's status on its own part, live.

## 3. Domain model

### 3.1 Machines

| Field | Notes |
| --- | --- |
| `location_id` | Who owns it (a team or the REFINERY). |
| `name`, `kind` | Kind is one of `cnc_router`, `3d_printer`, `mill`, `lathe`, `laser`, `waterjet`, `drill_press`, `other`. Each kind decides which file types make sense. |
| `pool_id` (optional) | Groups identical machines, e.g. "Printers (Bambu X1C)", so a job can target "any printer in the pool". |
| `run_mode` | `staff_only`, `self_serve` or `either` (see §5.3). |
| `shared` | Whether trusted Locations can queue jobs on it. |
| `status` | `available`, `busy`, `down` (with a reason). A down machine pauses its queue. |
| `hourly_rate`, `setup_fee` | Optional and only used when charging is on (§7). |
| `accepted_file_types` | For example `step, x_t, nc, tap` for the router, `stl, 3mf, step, gcode` for printers. |
| `max_stock_size` / `build_volume` | Lets the submit form warn when a part won't fit. |

### 3.2 Certifications

`machine_certifications`: `user_id`, `machine_id`, `level` (`operator` or `trainer`), `granted_by`, `granted_at`, `expires_at`.

- These drive self-serve: only certified people can claim and run a self-serve job.
- They also drive warnings in team tracking, like FRCBOM's "X isn't certified on the Lathe."
- Certifications on REFINERY machines are granted by REFINERY staff. The certified user can belong to any trusted team.

### 3.3 Parts (team side)

`build_parts`: `location_id`, `robot_id` (an existing robot storage location), `subsystem` (`build_subsystems` table), `name`, `part_number`, `type` (`in_house`, `cots`, `external`), `quantity_needed`, `quantity_done`, `material_item_id` (a TIMS `Item`, e.g. "6061 plate 1/4"), `status_id`, `priority`, `due_at`, `designer_id`, `notes`, `onshape_ref` (for a later Onshape sync), `revision`.

- **COTS lines** link to an existing `Item` and are filled from stock using the robot deployment that already exists (`put-on-robot`). This is the inventory link FRCBOM can't do properly: stock on one robot is reserved and can't be counted for another.
- **In-house and external lines** carry process steps.
- **Statuses** are customizable per Location, with defaults Not started → Design in progress → Ready to fab → In process → Done. Like FRCBOM, the Location also chooses which statuses count as "done" for analytics.

### 3.4 Process steps

`build_part_steps`: `part_id`, `sequence`, `process` (cut, print, tap, lathe, anodize, …), `machine_id` (nullable; can point at another Location's shared machine), `assignee_id`, `status`, `estimated_minutes`, `actual_minutes`, `started_at`, `finished_at`, `job_id` (set when the machine belongs to another Location).

A part's status can be worked out from its steps (all done means the part is done) or set by hand.

### 3.5 REFINERY jobs

`machine_jobs` belongs to the **REFINERY Location** (`location_id`) and records the requesting team (`requester_location_id`).

| Field | Notes |
| --- | --- |
| `step_id` | Nullable, so a team can queue a one-off job without tracking the part. |
| `machine_id` / `pool_id` | The target. Staff can move a job between machines in the same pool. |
| `title`, `quantity`, `needed_by`, `notes` | |
| `status` | See §4. |
| `cam_state` | `not_needed`, `needs_cam`, `cam_in_progress`, `cam_submitted`, `cam_approved`. |
| `run_by` | `staff` or `team`. Must be allowed by the machine's `run_mode`. |
| `material_source` | `refinery_stock` or `team_supplied` (§6). |
| `material_item_id`, `material_quantity` | The REFINERY item when using REFINERY stock. |
| `transfer_id` | The material transfer when the team supplies it. |
| `queue_position` | Manual order within a machine or pool (§5.1). |
| `operator_id` | Who is running it. |
| `estimated_minutes`, `actual_minutes` | |
| `charge_material`, `charge_time` | Booleans fixed when the job is accepted, plus the computed amounts. |
| `run_id` | When the job is batched into a nested sheet or print plate (§5.4). |

**CAD** is required to submit and comes from one of two sources (`cad_source`, §3.6):
- `onshape`: the job's `onshape_ref`, copied from the part when the job comes from a tracked step.
- `upload`: one or more CAD files the team uploaded.

**Files** (`machine_job_files`): `kind` is one of `cad`, `export`, `cam`, `drawing`, `photo` or `setup_sheet`, stored as in §3.7.
- `cad`: files the team uploaded.
- `export`: STEP or STL files TIMS fetched from Onshape for the pinned version. These are kept so the shop can work offline and so later Onshape edits don't change them.
- `drawing`: the optional part drawing used for checking finished parts (§3.8).

**Comments** (`machine_job_comments`): one thread shared by both Locations. This is how "needs info" questions get answered.

**History:** every status change is logged, for an audit trail on each job similar to `ItemHistory`.

### 3.6 CAD: Onshape first, uploads as a fallback

Most teams design in Onshape, so linking to Onshape is the default and the path the submit form leads with. Teams on other platforms (SolidWorks, Fusion, Inventor, and so on) upload CAD files instead. Both paths lead to the same thing: the job has fixed CAD files the shop can work from, which don't change after submission.

| | Onshape (`cad_source = onshape`) | Upload (`cad_source = upload`) |
| --- | --- | --- |
| What the team provides | A link to the part, pinned to a version | One or more CAD files |
| Files the shop works from | Exports TIMS saves when the job is submitted | The uploaded files themselves |
| Seeing that the CAD changed later | Automatic, through Onshape webhooks | The team uploads a new version, which counts as a revision |
| Thumbnail | From Onshape | Generated from the STL or 3MF when possible, otherwise a placeholder |

**Upload rules:**
- **Accepted file types per machine kind.** The router takes a CAD file (STEP or Parasolid); no DXF or other 2D file is required, because staff work from the CAD in CAM. Printers take STL, 3MF and STEP.
- **Units are required.** Each upload asks for inches or millimetres. STL files don't say which, and a scaling mistake is the most common reason a part comes out wrong.
- **Same rules as CAM files:** versions, checksums, the private disk, and size limits (§3.7). Uploading a new CAD version after the job is accepted sends it back to triage. After material has been cut, it counts as a team change (§7.1).
- **Encourage Onshape without blocking teams.** If a team that has Onshape connected uploads files, the form shows a short note suggesting a link instead. Nothing stops them.

The rest of this section covers the Onshape path.

**What the reference holds** (`onshape_ref`, a JSON column on `build_parts` and `machine_jobs`):

| Field | Notes |
| --- | --- |
| `document_id` | |
| `version_id` or `workspace_id` | Parts may point at a workspace while they're being designed. **Jobs must point at a version.** |
| `element_id` | The Part Studio or Assembly. |
| `part_id` | The part inside a Part Studio. |
| `configuration` | Onshape configuration string, if any. |
| `drawing_element_id` | Optional. Used for the drawing PDF export. |
| `microversion_id` | Recorded at link time so changes can be detected. |
| `name`, `thumbnail_path` | Cached for display. |

**Pinning to a version.** A cut has to match exactly what the team submitted. When a team submits a job from a workspace reference, TIMS creates an Onshape version named, for example, "REFINERY job #142" through the API and pins the job to it. If the user's Onshape permissions don't allow creating versions, TIMS asks them to choose an existing version instead.

**Exports at submit time.** REFINERY staff usually won't have access to a team's private Onshape documents, and teams shouldn't have to share whole robots with the shop. So when a job is submitted, TIMS fetches exports with the **submitter's** Onshape token and stores them on the job as `export` files (§3.7):
- STEP and STL from the Part Studio part, for every machine kind.
- No DXF export: the router works from the CAD, and staff produce toolpaths in CAM.
- A thumbnail for the queue cards.

Staff work from these stored exports. Opening the job in Onshape is a convenience for anyone who has access, not a requirement.

**Connecting Onshape.** Each user connects through OAuth, with an optional Location-level fallback connection, which is the model FRCBOM uses. Onshape limits API calls per account (FRCBOM cites 2,500 per day), so cache thumbnails and exports, and use Onshape webhooks rather than polling.

**CAD changed after submission.** TIMS watches each linked part for new microversions, using webhooks. If the part changes after a job was submitted, the job gets a "CAD changed in Onshape" badge, and the team chooses one of:
- **Keep the submitted version.** The job runs as pinned.
- **Revise.** Re-pin to a new version and re-export. Before the job starts, this is free, and the job returns to triage. After material has been used, it counts as a team change (§7.1).

**When Onshape is unavailable.** If Onshape is down, or an export fails, the team can switch the job to the upload path, or staff can attach exports by hand. Exports attached by hand are marked "manual export" in triage, so it's clear they didn't come from the pinned version.

### 3.7 Storing CAM and other job files

CAM output (router G-code and toolpaths, sliced 3MF or G-code for printers) lives in TIMS. It isn't in Onshape, and the machine screen must be able to fetch the exact approved file.

- **Disk:** a new private `fabrication` disk. It uses the existing `s3` driver (any S3-compatible bucket) in production and `local` in development. Never use the `public` disk, which item photos use today.
- **Layout:** `locations/{refinery_id}/jobs/{job_id}/{kind}/v{n}-{sha256-prefix}-{filename}`. Files are never overwritten: every upload is a new version.
- **Approval is tied to a version.** `machine_jobs.cam_approved_file_id` points at the exact file staff approved. Uploading new CAM puts `cam_state` back to `cam_submitted`. The kiosk and operators can only download the approved version.
- **Who uploads CAM:** the team when submitting, or REFINERY staff doing the CAM work. CAM made by staff is visible to the requesting team, so teams can learn from it and reuse it on reruns.
- **Access:** files are downloaded through a controller that checks `MachineJobPolicy` and then redirects to a short-lived signed URL. Only the requesting team and REFINERY members can download.
- **Checks:** each machine has a list of allowed file types and a size limit (default 100 MB, configurable). A SHA-256 checksum is stored for every file, and identical re-uploads are rejected.
- **Reuse:** when a job is cloned for a rerun or a second batch, its approved CAM is offered on the new job, provided it was made for the same pinned Onshape version and hasn't been deleted under the retention rule below.
- **Retention:** every job file (CAD, exports, CAM, drawings, photos, setup sheets) is deleted 30 days after the job **closes**. The job record, file metadata, check results and measurements stay.
  - A job closes at its last manufacture (the last completed run or rerun) or, for a job that ends without a part, when it is rejected, cancelled or closed after a final failure. Reopening it, or a rerun or reorder, resets the clock.
  - **Rerun after the files are gone:** the clone starts without files. An Onshape job re-exports from its pinned version (if the team's document still has it). An upload job asks the team to upload its CAD again. CAM has to be redone or uploaded again, and goes through approval as usual.

### 3.8 Optional part drawing, for checking the work

A team can attach a dimensioned drawing to a job. It isn't needed to make the part. It gives the REFINERY something to check the finished part against, and it settles disputes about whether a part is wrong.

**Where the drawing comes from:**
- **Onshape jobs:** pick a drawing element in the same document. TIMS exports it as a PDF of the pinned version when the job is submitted, so it always matches the pinned CAD.
- **Upload jobs, or teams that draw somewhere else:** upload a PDF or an image as `kind = drawing`.

**Key dimensions (optional).** When submitting, the team can list up to about 10 dimensions that matter, each with a nominal value, a tolerance and a label, e.g. "Bearing bore Ø1.125 +0.001/−0.000". These are stored in `machine_job_checks`. Checking against a whole drawing is slow, while checking a few critical features is quick.

**How the drawing is used:**
1. **Triage.** Staff glance at the drawing against the CAD and exports. If they disagree (wrong thickness, a missing hole), the job goes to `needs_info` before any material is cut. This is the cheapest place to catch mistakes.
2. **Completion.** If the job has a drawing or key dimensions, the operator must record a result before the job can be completed:
   - `pass`
   - `pass_with_notes`, e.g. "bore at +0.002, close to the limit"
   - `out_of_tolerance`
   They can enter measured values against each key dimension. Jobs without a drawing record `not_checked`, so nobody mistakes "no check" for "passed".
3. **Pickup.** The team sees the result and any measurements, and can accept or dispute the part within a configurable window (default 48 hours).

**How this ties into who pays (§7.1):**
- The part doesn't match the drawing or CAD: this is a **failure**. The REFINERY reruns it at its own cost.
- The part matches the submitted drawing and CAD, but the design itself was wrong: this is a **team change**.
- Without a drawing, disputes are decided against the submitted CAD or exports alone. Teams that care about tight tolerances have a reason to attach one.

### 3.9 Automatic CAD checks against REFINERY design rules

The REFINERY writes down design rules for each machine (minimum wall thickness, maximum overhang, minimum inside corner radius, and so on). TIMS checks submitted CAD against them **before** the job reaches the queue. Students get feedback while they can still fix the model, and staff stop spending triage time on problems a machine could find.

#### Rules

A **rule set** belongs to a machine, a machine pool, or a machine kind at the REFINERY (more specific wins). A rule set can also be narrowed to one material, e.g. "PETG on the X1C pool".

Each rule has:

| Field | Example |
| --- | --- |
| `check` | `min_wall_thickness`, picked from the built-in checks below |
| `threshold` | `1.2 mm` |
| `severity` | `error`, `warning` or `info` |
| `message` | "Walls under 1.2 mm print poorly with a 0.4 mm nozzle." |
| `help_url` | A link to the REFINERY's design guide entry, ideally with a picture of what a good model looks like |
| `enabled` | |

What the severities do:
- **`error`** blocks submission unless staff grant an override on that job.
- **`warning`** lets the team submit after ticking "I understand". The acknowledgement and who made it are recorded, and staff see the warning badge in triage.
- **`info`** is shown only, e.g. an estimated print time.

Staff can **override** any result on a specific job, with a reason. The override is logged.

The REFINERY's rules also generate a readable **design guide** page in TIMS ("Designing for the REFINERY"), so teams can read the rules before they model.

#### Where each check runs

Checks run in one of three places, picked by where the CAD came from and what's being checked:

| Where it runs | Used for | Why |
| --- | --- | --- |
| **FeatureScript, through the Onshape API** | Geometry checks on Onshape jobs (most jobs) | Works on Onshape's exact solid model, not a mesh. It runs on Onshape's servers, needs no file parsing, and the same code gives students live feedback inside Onshape. |
| **TIMS itself (PHP)** | Checks that need no geometry: material and thickness against REFINERY stock, part number present, units declared, fits a stocked sheet size, material area | These need TIMS data such as inventory, which FeatureScript can't reach. They use bounding boxes and metadata returned by the other two. |
| **`fab-checker` service** | Slicing every printer job, and geometry checks on **uploaded** CAD | No slicer runs inside Onshape, and uploaded files never reach Onshape. |

#### Onshape jobs: FeatureScript checks

The REFINERY keeps **one FeatureScript library** of checks, used two ways:

1. **Official check at submit.** TIMS runs the library on the job's **pinned version** through Onshape's API, using the submitter's Onshape connection, and passes the thresholds from the rule set as parameters. Students can't skip or tamper with it, and it always uses the current library. Onshape's API appears to have an endpoint that runs FeatureScript on a Part Studio at a given version; confirm this before building (§13).
2. **Live feedback while modeling (optional).** The same library is published as a "REFINERY design check" custom feature in a public Onshape document. Students add it to a Part Studio, pick a machine, and see problems highlighted while they work. This is advisory only: a student can delete or suppress the feature, which is why the check at submit is the one that counts.

| Machine | Check | How FeatureScript does it | How reliable |
| --- | --- | --- | --- |
| Printer | Fits the build volume | Part bounding box against the machine's build volume, in the chosen orientation and the 6 axis-aligned ones | Exact |
| Printer | Maximum overhang angle | Downward-facing face normals against the build direction, reported as the area over the limit | Exact for a given orientation |
| Printer | Minimum hole or feature size | Radii of circular edges, plus width of small faces | Exact for holes, approximate for other features |
| Printer | Minimum wall thickness | Distance between opposite faces, sampled and capped so it fits within Onshape's time limits | Approximate. Default to a warning. |
| Router | Part is 2.5D (cuttable from a plate) | All faces flat and either parallel or perpendicular to the plate; pockets allowed | Exact |
| Router | Plate thickness matches stock | Distance between the top and bottom faces, compared with the thicknesses TIMS passes in | Exact |
| Router | Inside corner radius ≥ tool radius | Inside vertical edges with no fillet, or a fillet smaller than the smallest tool's radius (e.g. 0.0625" for a 1/8" end mill) | Exact. More reliable than checking the DXF, because it runs on the solid itself. |
| Router | Slot or gap width ≥ tool diameter | Distance between parallel opposite faces of slots and cutouts | Exact |
| Router | Hole sizes | Radii of circular edges against the tool and drill list, with tap-drill hints | Exact. Shown as information. |
| Both | Material assigned, and matches the job | Part material property | Exact, if FeatureScript can read material (§13). Otherwise TIMS reads it from the API metadata. |

The watertight-mesh check isn't needed for Onshape jobs, because Onshape parts are always valid solids.

Each failing result returns the problem faces or edges and a point in space, so the custom feature highlights them in Onshape and TIMS can mark them in its own preview.

**Maintaining the library:**
- The FeatureScript source is mirrored in this repo (e.g. `featurescript/refinery-checks/`) so changes are code-reviewed. The published Onshape document is versioned to match.
- TIMS records which library version ran on each job.
- If a Part Studio contains an outdated version of the custom feature, the submit form shows "update your REFINERY check". The check at submit always uses the current version.
- **API limits:** each check at submit costs one API call against the submitter's account. Re-run only when the pinned version, orientation, material or rule set changes.
- **Ownership:** FeatureScript is a niche language, so name someone at the REFINERY or on the TIMS team who owns the library.

#### Printer jobs: slicing

Every printer job, from Onshape or upload, gets a headless slicing run in `fab-checker`. It uses the STL that TIMS exported from Onshape or the file the team uploaded, the job's orientation, and the REFINERY's printer and material profile:

| Check | Result |
| --- | --- |
| Slices cleanly | Slicer errors become `error` results. This is the most trustworthy printer check. |
| Print time and filament | `info` results. Feed `estimated_minutes`, the queue's estimated start times, and material use (§6). |

**Print orientation:** overhang and slicing results only mean something for a given orientation. The submit form lets the team pick an orientation (defaulting to "largest flat face down"), shows it in a 3D preview, and stores it on the job. Staff can change it at triage, which re-runs the checks.

#### Uploaded CAD: geometry checks in `fab-checker`

Uploaded CAD never reaches Onshape, so its geometry checks run in `fab-checker`. **Decided 2026-11-14 not to build this:** only 1–2 teams use CAD outside Onshape, so uploads get staff review plus slicing. The table below is kept for reference if that changes.

If it is built:

| Machine | Check | How it works | How reliable |
| --- | --- | --- | --- |
| Printer | Fits the build volume | Bounding box of the mesh | Exact |
| Printer | Watertight / manifold mesh | Open edges, non-manifold edges, flipped faces | Exact. This is the most common cause of a failed slice. |
| Printer | Units look wrong | A part under ~2 mm or over ~1 m when the declared units are mm | Heuristic. Always a warning. |
| Printer | Minimum wall thickness | Ray-casting inward from sampled surface points | Approximate. Default to a warning. |
| Printer | Maximum overhang angle | Downward-facing triangles against the build direction | Depends on orientation |
| Router | Units declared and plausible | DXF `$INSUNITS` header against the units the team declared | Exact |
| Router | All profiles closed | Open polylines or arcs that don't join | Exact. This is the most common router problem. |
| Router | Duplicate or overlapping lines | Overlapping entities that would cut twice | Exact |
| Router | Inside corner radius ≥ tool radius | Inside corners in the DXF profiles | Exact |
| Router | Slot or gap width ≥ tool diameter | Narrow gaps between profiles | Exact |
| Router | Stray entities | Text, dimensions or construction lines on cutting layers | Exact |

#### TIMS-side checks (no geometry)

These run in PHP on bounding boxes and metadata from the other two:
- The requested material and thickness exist in REFINERY stock, or the material is team-supplied.
- The part fits a sheet size the REFINERY stocks.
- Units are declared on every upload.
- The part has a part number, if the REFINERY requires one.
- Material area: bounding area plus kerf allowance, in square inches. This feeds `material_quantity` (§6.3).

#### When checks run

1. **On upload or link**, while the team is still filling in the form. Checks run in the background. FeatureScript and TIMS checks return within seconds, and slicing takes up to a minute. The team can fix the model and re-link or re-upload without submitting.
2. **On submit**, results are frozen against the exact pinned version or file versions submitted, and the library version that ran.
3. **On any new CAD or CAM version**, or a change of orientation, material or rule set, checks run again.

Results are stored per run in `cad_check_runs` and `cad_check_results`. The job shows a summary such as "2 warnings, acknowledged", and the queue card shows a badge.

#### The `fab-checker` service

A Python container added to `compose.yaml` next to `laravel.test`, `mariadb` and `redis`. It contains:
- A headless slicer CLI with the REFINERY's printer and filament profiles. The REFINERY uses **Bambu Studio**; verify that its command-line slicing works headless in a Linux container, and fall back to OrcaSlicer's CLI with the same Bambu profiles if it doesn't.
- No geometry checks for uploaded CAD: only 1–2 teams use CAD outside Onshape, so uploads get staff review plus slicing.

How it's wired:
- Laravel sends a queued job (`RunCadChecks`) with a short-lived signed URL to the file and the rule set as JSON.
- The service returns a JSON list of results, including problem locations for the preview.
- **Security:** it parses untrusted files from students, and slicers and CAD parsers have a history of security bugs. Run it with no outbound network access, a read-only filesystem except a temporary directory, CPU and memory limits, a timeout per job (e.g. 120 s), and a file-size limit. A crash or timeout produces a "couldn't check" warning. It never silently passes a file.

## 4. Job lifecycle

```
            ┌────────────── cancelled (team, any time before in_progress)
            │
draft ─► submitted ─► triage ─┬─► needs_info ──(team replies)──► triage
                              ├─► rejected (with reason)
                              └─► accepted
                                     │
                    cam_state = needs_cam?  ── yes ─► CAM work (staff claims) ─► cam_approved
                                     │                                               │
                                     ▼                                               ▼
                                   queued  ◄─────────────────────────────────────────┘
                                     │
                     (staff-run: operator starts; self-serve: certified team member claims)
                                     ▼
                                in_progress ──► failed ──► (requeue | needs_info | cancelled)
                                     │
                                     ▼
                         verification (if drawing / key dims; §3.8)
                                     │  pass | pass_with_notes ──────────┐
                                     │  out_of_tolerance ──► failed      │
                                     ▼                                    ▼
                                 completed ──► ready_for_pickup ──► picked_up ──► (disputed ──► failed | accepted)
```

- **Before submit**, automatic CAD checks (§3.9) run. Errors block submission and warnings must be acknowledged, so most problems with files never reach triage.
- **Triage** is where staff review the check results and any overrides, check that the files fit the machine, decide `run_by`, confirm the material source, and set whether charges apply. Doing triage in one step lets staff handle 30 teams consistently.
- **CAM is a separate track, not a separate queue.** A job can be accepted while its CAM is still pending. It shows in the queue with a "Needs CAM" badge and can't be started until `cam_approved`. Teams that submit their own CAM go to `cam_submitted`, and staff approve or send it back, because bad G-code crashes the shared router. Staff can turn on "trusted CAM" per team or user to skip that review for printers.
- **Failed** is a real state, so reruns and wasted material are recorded. Failures are the REFINERY's cost (§7.1). A rerun after a failure keeps the job's place in the queue.
- **Team changes** are not failures: cancelling after the job started, or revising the CAD after material was cut. These are recorded as `cancelled_by_team` or `revised_by_team` events, and the team pays for them if charging is on (§7.1).
- **Pickup:** finished parts go into a REFINERY storage location per team (a "pickup bin" with a printable QR label). Scanning it with the existing `BarcodeScanner` marks the job picked up. The team's linked step then moves to done, or to the next step.

## 5. The queue

### 5.1 Ordering (staff decide by hand)

- Each machine and each pool has an ordered list. New jobs go at the end, so the default is first come, first served.
- Staff drag to reorder. Each move is logged with an optional reason, so teams can see why a job jumped ahead.
- Signals shown next to each job help staff decide but never reorder anything automatically:
  - `needed_by` (competition dates aren't stored)
  - the team's jobs already ahead in this queue
  - the team's machine hours this week and this season
  - estimated time and material
- **Optional caps per team** (a REFINERY setting): the maximum number of active queued jobs per team per machine pool. At 10 to 30 teams in build season, this is the cheapest way to stop one team flooding the router without building quotas.

### 5.2 Views

- **REFINERY board:** Kanban columns Triage, Needs CAM, Queued, In progress, Done/pickup, with filters by machine, pool and team.
- **Machine screen (kiosk/TV mode):** a full-screen page for each machine showing the job running now, the next few jobs, and files and setup sheets. It works on a shop tablet. An operator logs in with a QR or short code (the same pattern as transfer pairing codes) to start and finish jobs. This is the TIMS version of FRCBOM's "machine stations".
- **Team view:** on each part and step, the job's status, queue position ("4th on Router, about 6 h of work ahead"), comments and files. There is also a "My REFINERY jobs" list for each team.
- **Estimated start time:** the sum of estimated minutes ahead in the queue, divided by the number of machines in the pool. It's approximate, but teams mostly want to know whether the job will be ready by Thursday.

### 5.3 Who runs it

The machine's `run_mode` and the job's `run_by` decide this together:

| `run_mode` | Who can start the job |
| --- | --- |
| `staff_only` | REFINERY members with a certification on that machine. |
| `self_serve` | Certified users from the requesting team. A staff member may also start it. |
| `either` | Staff choose at triage. |

A self-serve team member may work only on **their own team's** jobs and sees other teams' jobs only as anonymized "Job by Team ####". They can't see other teams' files. That keeps one team's CAD away from competing teams.

Optional **machine time slots** (a calendar of bookings) are a natural self-serve extension, but they belong in a later phase. A queue covers most of the need.

### 5.4 Runs: batching jobs on one sheet or plate

The router and printers work best when jobs are batched: several teams' parts nested on one 4×8 polycarbonate sheet, or several prints on one plate.

A `machine_runs` table holds `machine_id`, `material_item_id`, `status`, `nested_file`, `operator_id`, `started_at`, `finished_at`, `actual_minutes` and `material_used`. Staff add accepted jobs to a run, which requires them to use the same material and thickness. Starting or finishing the run starts or finishes every job in it.

Charges are split across the jobs in a run, in proportion to each job's estimated area or print time, with a manual override.

This is phase 3 or later, but the job table should have `run_id` from the start so nothing has to be migrated.

## 6. Material

### 6.1 REFINERY stock (`material_source = refinery_stock`)

- At **accept**, the job reserves `material_quantity` of the REFINERY item. This needs a new reserved quantity, subtracted in `getAvailableQuantityAttribute` like pending transfers.
- At **start** (or run start), stock is taken out through the `Item` stock methods, so a `StockMovement` row records the unit cost.
- If the job **fails**, the material is still used up and the REFINERY absorbs it (§7.1). If the **team** cancels or revises after material was cut, the material used is charged to the team.

### 6.2 Team-supplied (`material_source = team_supplied`)

There are two options. The team picks one per job:

- **Linked transfer (tracked).** Submitting the job offers "send material now", which creates a normal `Transfer` (permanent, or a loan for leftovers) to the REFINERY with `job_id` set. It is received into a "Customer material: Team ####" storage location at the REFINERY. Leftover material can be returned with the existing transfer return flow.
- **Drop-off (untracked).** The team brings stock in person, and staff tick "material received" on the job. There are no inventory movements; it is just a note.

### 6.3 Units: square inches, grams and linear inches

**Decision:** sheet and plate stock is tracked in **square inches**. One unit of `quantity_on_hand` is one square inch, which fits the existing whole-number quantity with no schema change.

- **Per item:** add `unit` (`each`, `sq_in`, `g` or `in`) plus the size of the unit people buy and count in: `sheet_width_in` and `sheet_length_in` for sheet items, `spool_grams` for filament, and `stick_length_in` for bar and tube. A 24×48 sheet then becomes 1,152 units when received, a 1 kg spool 1,000 units and a 48 in stick 48 units.
- **Display:** show sheet items in a way people understand, such as "2 sheets + 340 sq in (24×48)", while storing square inches. Low-stock thresholds and receiving quantities on purchase orders are entered in sheets and converted.
- **Cost:** `Item.cost` becomes cost per square inch for these items. Receiving a $96 sheet of 1,152 sq in records 0.0833/sq in on the `StockMovement`. Check that `cost` has enough decimal places (it's `decimal:2` today, which isn't enough).
- **What a job uses:** the job's `material_quantity` is the area of the part's bounding rectangle plus a configurable kerf and margin allowance, rounded up. TIMS calculates it from the CAD bounding box (Onshape or STEP) when it can, and staff can adjust it in triage. In a batched run (§5.4), the run's actual area used is split across its jobs in proportion to each job's area.
- **Offcuts** stay in the same item's square-inch count. A storage location such as "Offcut rack" can hold them separately if the REFINERY wants.
- **Other units:** filament is tracked in grams (spools as the display unit; the job's amount comes from the slicer estimate) and bar and tube stock in linear inches (sticks as the display unit; the job's amount is the part length plus a cut allowance).

## 7. Charges (optional)

REFINERY settings, which machines can override:

- Charge for material: off, at item `cost`, or at cost plus a markup %.
- Charge for machine time: off, or `hourly_rate × actual_minutes` plus `setup_fee`.

### 7.1 Who pays when something goes wrong

**Decision:** failures are the REFINERY's cost. Changes the team makes are the team's cost.

| Situation | Who pays (when charging is on) |
| --- | --- |
| Machine fault, tool breaks, a job fails | REFINERY |
| Operator error | REFINERY |
| CAM problem, whether staff or the team wrote the CAM | REFINERY |
| The rerun after any of the above | REFINERY. The rerun keeps the job's place in the queue. |
| Team cancels **before** the job starts | Nobody. Reserved material is released. |
| Team cancels **after** the job starts | Team, for material used and machine time so far. |
| Team revises the CAD after material was cut | Team, for the material and time already used. The revised job goes back through triage. |
| Team changes quantity after the job starts | Team, for the extra material and time. |
| Part doesn't match the submitted drawing or CAD (found at verification or in a dispute) | REFINERY. It counts as a failure (§3.8). |
| Part matches the submitted drawing and CAD, but the design was wrong | Team. It counts as a team change. |
| Team uploaded CAD in the wrong units | Team, if the units the team declared on the upload were wrong. |

Operators record a failure with a reason (`machine`, `tooling`, `cam`, `material_defect`, `operator`, `other`). This gives the REFINERY data on why runs fail, separate from team changes.

Charges are worked out when a job completes and posted through the existing **trust relationship** between the team and the REFINERY with `debit()`/`credit()`, so they appear in the trust history and its CSV export. The relationship's charge setting (`always`, `ask`, `never`) applies:

- `always`: posted automatically.
- `ask`: the team gets an "approve charge" prompt, reusing the price-override approval pattern from transfers.
- `never`: amounts are recorded on the job for reporting, and no balance changes.

**Decision:** a team must have an active trust relationship with the REFINERY to submit jobs. After #257 every team has a locked REFINERY relationship, so that relationship is the eligibility check. The REFINERY side gets one switch per relationship, `refinery_allow_machine_jobs` (default on), to pause a team's submissions. Identify the REFINERY only through `config('tims.refinery_location_id')` and the #257 helper.

## 8. Team manufacturing tracking (the FRCBOM-like part)

These are team-side features built on parts and steps. Each can be switched on or off per Location so smaller teams aren't overwhelmed.

| Feature | Notes |
| --- | --- |
| BOM per robot and subsystem | Import from an Onshape BOM CSV (the existing `BomImportModal` flow, extended to create `build_parts`); live Onshape sync later. Re-imports show what was added, changed or removed, and mark changed parts as **Revised** if work had already started. |
| Card, table and Kanban views | Filters by machine, material, status, assignee and type. |
| Process steps | Per-step machine, assignee and status. "Send to REFINERY" on any step whose process a shared machine supports. |
| Part numbers | A pattern per Location (e.g. `YR-SS-NNN`), with bulk generation. |
| Drawings and files | Per part. These are reused when a step becomes a REFINERY job. |
| Deadlines and priority | Per part and per robot. Overdue and due-soon flags. |
| Assignments and certifications | Designer per part, operator per step. Warnings when someone isn't certified on the machine. A "My parts" page for each person. |
| Estimates vs. actuals | Per step. These feed analytics: burndown per robot, cycle time per process, estimate accuracy, and projected finish against the robot's deadline. REFINERY queue time shows as its own wait segment, which is useful data for the REFINERY. |
| Material from team stock | In-house steps can deduct the material item when they start, through the normal stock methods. |
| Finished parts into inventory | When a part is done, it can be placed straight on its robot (the robot deployment already exists) or stocked as a spare `Item`. |

Leave out of scope unless we decide to compete with FRCBOM directly: meeting and attendance planner, Slack/Discord bot, and custom roles. Those are separate projects. FRCBOM already does them. (No FRCBOM integration is planned: teams don't use it; see §13.)

## 9. Permissions

| Action | Who |
| --- | --- |
| Create and edit parts and steps | Team `inventory_manager`+ (and `member` if a Location setting allows it, like FRCBOM's member editing). Assignees can update their own steps. |
| Submit or cancel a REFINERY job | Team `member`+ with an active REFINERY trust relationship whose `refinery_allow_machine_jobs` is on. Cancel only before `in_progress`. |
| Triage, reorder, assign, reject | REFINERY `inventory_manager`+. |
| Do CAM work, start and finish staff-run jobs | REFINERY members certified on that machine. |
| Start and finish self-serve jobs | Certified users from the requesting team, for their own team's jobs only. |
| Manage machines, rates, certifications | REFINERY (or team) `admin`. |
| See job files | The requesting team and REFINERY members. Never other teams. |

These map onto `LocationPolicy` plus a new `MachineJobPolicy`. Cross-Location checks combine `TrustRelationship` with membership in the requesting team.

## 10. Notifications

New notification types, each controlled by the existing `NotificationPreference` system:

- For the REFINERY: job submitted; team replied to needs-info; machine down; queue getting long (daily digest).
- For the team: job accepted, rejected or needs info; CAM sent back; job started; job failed; **ready for pickup**; charge needs approval.
- Assignee or operator: step assigned; job claimable on a machine you're certified for (self-serve).

Add the queue summary to the existing daily and weekly digests in `routes/console.php`.

## 11. Rough tables

```
machines(id, location_id, pool_id?, name, kind, run_mode, shared, status, status_note,
         hourly_rate?, setup_fee?, accepted_file_types json, limits json, timestamps)
machine_pools(id, location_id, name, kind)
machine_certifications(id, machine_id, user_id, level, granted_by, granted_at, expires_at?)

build_subsystems(id, location_id, robot_storage_location_id, name, sort_order)
build_part_statuses(id, location_id, name, color, sort_order, counts_as_done, is_pre_fab)
build_parts(id, location_id, robot_storage_location_id, subsystem_id?, name, part_number?,
            type, quantity_needed, quantity_done, material_item_id?, item_id? (COTS),
            status_id, priority, due_at?, designer_id?, notes?, onshape_ref json, revision,
            revised_at?, timestamps, soft deletes)
build_part_steps(id, part_id, sequence, process, machine_id?, assignee_id?, status,
                 estimated_minutes?, actual_minutes?, started_at?, finished_at?, job_id?)
build_part_files(id, part_id, kind, path, version, uploaded_by)

machine_jobs(id, location_id (REFINERY), requester_location_id, step_id?, machine_id?, pool_id?,
             run_id?, title, quantity, needed_by?, status, cad_source (onshape|upload),
             onshape_ref json? (version required when cad_source = onshape), cad_units?,
             cad_changed_at?, cam_state, cam_approved_file_id?, failure_reason?,
             verification_result? (pass|pass_with_notes|out_of_tolerance|not_checked),
             verified_by?, verified_at?, disputed_at?, dispute_note?, print_orientation json?,
             check_summary? (clean|warnings_acknowledged|errors_overridden), run_by, material_source,
             material_item_id?, material_quantity?, transfer_id?, queue_position, operator_id?,
             estimated_minutes?, actual_minutes?, charge_material, charge_time,
             material_charge?, time_charge?, trust_transaction_id?, submitted_by,
             submitted_at, accepted_at?, started_at?, completed_at?, picked_up_at?, timestamps)
machine_job_files(id, job_id, kind, disk, path, original_name, version, size_bytes, sha256,
                  units?, source (team|staff|onshape_export|manual_export), uploaded_by?, timestamps)
machine_job_checks(id, job_id, label, nominal, tol_plus, tol_minus, units, measured?,
                   result? (pass|fail), sort_order)
cad_rule_sets(id, location_id, scope_type (machine|pool|kind), scope_id?, kind?,
              material_item_id?, name, enabled)
cad_rules(id, rule_set_id, check, threshold json, severity (error|warning|info), message,
          help_url?, enabled, sort_order)
cad_check_runs(id, job_id, file_id? (null for FeatureScript runs), onshape_version_id?,
               engine (featurescript|fab_checker|tims), engine_version (library or slicer version),
               rule_set_snapshot json, status (pending|done|failed|timeout), started_at, finished_at)
cad_check_results(id, run_id, rule_id?, check, severity, passed, measured json?,
                  locations json?, acknowledged_by?, acknowledged_at?,
                  overridden_by?, override_reason?, overridden_at?)
onshape_connections(id, user_id?, location_id?, oauth tokens (encrypted), onshape_user_id,
                    expires_at, timestamps)   -- per user, with an optional Location fallback
machine_job_comments(id, job_id, user_id, location_id, body, timestamps)
machine_job_events(id, job_id, user_id?, from_status?, to_status, data json, created_at)
machine_runs(id, location_id, machine_id, material_item_id?, status, nested_file?,
             operator_id?, started_at?, finished_at?, actual_minutes?, material_used?)

trust_relationships + refinery_allow_machine_jobs (REFINERY side only; see #257)
items + unit (each|sq_in|g|in), sheet_width_in?, sheet_length_in?, spool_grams?, stick_length_in?; cost needs more than 2 decimals
items (reserved_for_jobs is derived from machine_jobs, not stored)
```

Services: `MachineJobService` (state changes, queue order, reservations, charges), `BuildPartService` (BOM import and diff, step progress), and an extended `TransferService` for transfers linked to jobs.

**Files:** see §3.7. Job files go on the private `fabrication` disk and are served through permission-checked controllers and short-lived signed URLs.

**Onshape:** an `OnshapeClient` service handles OAuth token refresh, creating versions, export translations, thumbnails and webhook registration. It caches aggressively because of Onshape's per-account call limits.

## 12. Phasing

The queue is the problem shared across teams, and it doesn't need a full BOM to be useful, so it comes first. Jobs carry a nullable `step_id` so team tracking can attach later.

| Phase | Scope | Why this order |
| --- | --- | --- |
| **0. Onshape connection** | Onshape OAuth (per user, with a Location fallback), `OnshapeClient`, parsing references from Onshape URLs, creating versions, STEP/STL and drawing PDF exports, thumbnails. | Onshape is the preferred CAD path. Because uploads work without it, phase 0 can run **in parallel** with phase 1 instead of blocking it. |
| **1. Queue MVP** | Machines and pools, the REFINERY's per-team submission switch, the private `fabrication` disk, job submission with CAD from an Onshape link (once phase 0 lands) or an upload (with units), optional drawing and key dimensions, optional CAM upload with versions, triage, CAM states and approval, manual queue with reordering, staff-run start and finish, verification against the drawing at completion, failure reasons, pickup disputes, comments, pickup bins, notifications, team "My jobs" view. | Solves the immediate pain for 10 to 30 teams. |
| **1b. CAD checks** | Start with a short **prototype**: confirm the Onshape endpoint that runs FeatureScript, and what FeatureScript can measure (§13). Then: rule sets and a rules editor for REFINERY staff, the generated design guide page, TIMS-side checks, the FeatureScript library run at submit with the exact checks first (build volume, 2.5D, plate thickness, inside corner radius, slot width, hole sizes, overhang), acknowledging warnings, overrides, highlighting problems in the preview, and `fab-checker` with the slicer only (locked down, as in §3.9). Then the public custom feature for live feedback in Onshape, and the approximate checks (wall thickness). No geometry checks for uploads (decided 2026-11-14). | Most jobs come from Onshape, so FeatureScript covers the most jobs with the least infrastructure. The slicer is the one server-side piece every printer job needs. |
| **2. Material, charges, self-serve** | Partial-use stock units: square-inch sheet, gram filament and linear-inch bar/tube items (unit, sheet/spool/stick size, cost precision, display in sheets, spools and sticks), REFINERY-stock reservation and deduction, team-supplied via linked transfer or drop-off, optional material and time charges through trust following the rules in §7.1, certifications, self-serve claiming, machine kiosk screen, per-team caps, "CAD changed in Onshape" detection. | Builds on the stock and trust code that already exists. |
| **3. Team manufacturing tracking** | Parts, subsystems, custom statuses, steps, "Send to REFINERY" from a step, BOM CSV import with diff, part numbers, card, table and Kanban views, deadlines, assignments, My parts, finished parts onto robots. | The FRCBOM-like depth. Reuses machines and certifications from phase 2. |
| **4. Analytics and batching** | Estimates vs. actuals, burndown and projected finish, REFINERY utilization and wait-time reports, runs (nesting), optional time-slot booking. | Needs real data from phases 1 to 3. |
| **5. Live Onshape BOM sync** | Replace the CSV import with a live BOM from Onshape assemblies, using the phase 0 connection plus webhooks. (No FRCBOM connector: teams don't use FRCBOM.) | Phase 0 already covers single-part CAD. Syncing whole assemblies is the expensive part. Decide after phase 3. |

## 13. Open questions

Decided on 2026-11-14 and recorded above: square inches for sheet material (§6.3), trust relationship required (§7), the REFINERY pays for failures and teams pay for their own changes (§7.1), Onshape is the preferred CAD source with uploads as a fallback (§3.6), CAM is stored in TIMS (§3.7), and a drawing for checking parts is optional (§3.8).

Also decided on 2026-11-14:
- **Material units:** filament in grams, bar and tube stock in linear inches (§6.3).
- **Router files:** no DXF needed; a CAD file is enough (§3.6).
- **Onshape versions:** TIMS may create a version in a team's document on submit.
- **Slicer:** Bambu Studio (§3.9).
- **CAD outside Onshape:** only 1–2 teams, so no geometry checks for uploads (§3.9).
- **FeatureScript library:** owned by the REFINERY.
- **Competition calendar:** not stored.
- **External processes:** in scope, as process steps with no machine (phase 3).
- **FRCBOM:** teams don't use it; no coexistence or connector.
- **File retention:** all manufacturing files deleted 30 days after the job's last manufacture (§3.7).

Still open:
1. **The REFINERY's design rules:** which rules, thresholds and severities for each printer pool and for the router, and the tool list. Deferred; the rules editor and FeatureScript checks wait for them, while slicing goes ahead.
2. **Onshape FeatureScript endpoint (to verify):** confirm that Onshape's API can run a FeatureScript function on a Part Studio at a version, its time and size limits, and its cost against the API quota. The whole FeatureScript-first design rests on this.
3. **What FeatureScript can read (to verify):** whether it can read a part's assigned material and other properties directly, or whether TIMS must read them from the API metadata instead.
