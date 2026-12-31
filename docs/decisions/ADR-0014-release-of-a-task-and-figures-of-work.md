# ADR-0014: A task keeps its release, and the module Work counts the work for others

- **Status:** Proposed, 29.12.2026, solution architecture. Built with release 0.35.
- **Deciders:** Solution architect, product owner
- **Related:** S-1932 to S-1943, S-2061, S-2063, S-2067, ADR-0002 (modules), `docs/stories/next/E19-products-0.35.md`

## Context

The module `product` (Business) plans releases and initiatives over several projects. Tasks belong to the module `work` (Community), which must run without `product` and must not know its tables. Three questions had to be answered before the first story: where it stands which release a task is in, who counts how much of the work is done, and what a person sees who may not open all projects of a product.

## Decision

1. **A task is in one release at most, and the task keeps its id.** `issues.release_id` stands beside `issues.sprint_id`. A change is an entry in the history of the task, so a burnup can be read for days that are over. There is no table `release_items`: it would need a second history. A task without a release of its own counts with the release of its epic, at every point in time: the epic is read from the history of the task, the release of the epic from the history of the epic. A sub-task has no release, it goes with its task.
2. **The id has no foreign key** (ADR-0002, rule for optional modules). `work` asks the contract `Modules\Work\Contracts\Releases` for names, choices and whether a release takes a task. Without an answer (module missing or switched off, person without `product.view`) the task shows no such field, and the id stays in the row for the day the module is back. An id that `product` no longer knows has no name and is shown as empty. The size of a task (XS to XL) is kept and shown the same way.
3. **What belongs to an initiative, the order of the product and the state of refinement stay in tables of `product`** (`product_initiative_items`, `product_backlog_items`), keyed by the id of the task without a foreign key. They have no picture over time that needs the history of the task.
4. **`work` counts, nobody else.** The contract `Modules\Work\Contracts\Figures` gives for sets of tasks: how many, points, minutes and sizes, how many have an estimate, and how much of each is done; and the same for each day of a period. Epics and sub-tasks do not count, as in a sprint. `Sprints` and `Figures` walk back through the history with the same code (`Modules\Work\Domain\Counting`), so a sprint and a release with the same tasks agree on each day. The type of a task is part of its history: what became a sub-task or an epic counted until that day. A walk goes back at most 400 days and rebuilds at most 5,000 tasks; above that there is no picture, and the page says so. Points are whole tenths and minutes are whole numbers, also at the border of the contract, so that they can be added up; only a page shows decimal text. Nothing is a float. No measure is turned into another.
5. **Every sum is kept by project.** The contract answers by project, and a kept picture (a goal that was closed, a release that is out) stores its sums by project. `product` adds up those the person may open.
6. **What a person may not open is left out of the sums, unless the company decides otherwise.** The setting `product.whole_figures` is off at first. When it is on, everybody who may see the product reads the same whole figure and is told that it includes work in projects they cannot open, never title, key or name of it. This is the careful start for decision 3 of E19.
7. **`product` asks `work` about tasks only through contracts:** `Figures`, `Releases` (answered by `product`) and `ProductTasks` (rows, search, order inside a project, making a task). The rights of the person are asked inside `work`.

## Consequences

- `release_id` has to be handled wherever `sprint_id` is: form, list, change of many tasks, file, history, restoring a deleted task.
- A project cannot leave a product while tasks of it are in an open release or an initiative, else work would vanish from sums without a trace.
- A task that was deleted for good (after 90 days) is gone from the days of a release that is still open. A release that is out keeps its picture.
- A task is in one initiative at most, itself or through its epic. `product` listens to `Happened` (a changed epic) and `TaskGone` (a task that comes back) and takes out the task's own entry when an initiative holds its epic.
- `issues.rank` sorts by signs (collation "C") on PostgreSQL, whatever language the database has.
- S-1942 (time of the team) attaches to `Figures` for the open work and to `TeamHours` for the hours; S-2071 (portal) attaches to the class `Ideas`, which knows contacts as people who asked. Neither is built here.

## Alternatives

- **`release_items` in `product`:** clean borders, but a second history for the same change, and "the release of the epic" would need the history of `work` all the same.
- **Whole sums for everybody:** one percent for all, but it tells people that there is more work than they may open. It is the other value of the setting.
