# Release notes 0.20.0 „Zumbul“

Status: finished on 25.12.2026, published in release 0.29.0 of 28.12.2026.

0.20 lets the software watch over the way of working: rules look at amounts and hours, and a step in a workflow says who may take it, what it needs and who is told. It is named after the hyacinth, one of the first flowers in a Bosnian garden.

## What is new in 0.20

| Area       | Content                                                                                                                                                     |
| ---------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Workflows  | A step can be kept for the reporter, for people with a role, or for somebody other than who took the last step                                              |
| Workflows  | A step can ask for a description, a start date, a sprint, a label, booked time or an own field                                                              |
| Workflows  | A step can tell the reporter, the assignee, the project lead or people with a role                                                                          |
| Workflows  | Open an older version and bring it back; move statuses in the drawing and draw transitions                                                                  |
| Automation | Rules on invoices, absences and time take conditions, for example "amount is at least 5,000 BAM"                                                            |
| Automation | The step that changes a task sets dates, estimate, points, sprint, work package, labels and own fields and empties most of them; the history names the rule |
| AI         | Limits for the cost of a month, for each person and for each use                                                                                            |

## Before you update

- Make a backup first. Issued documents stay as they are.
- If you come from 0.16, read the notes of 0.17, 0.18 and 0.19 below too: this update contains all four.
- Workflows and rules you have keep working as before. The new conditions are empty until you set them.
- Rules of a project on absences or time never ran before, although they could be saved. After the update they do. Open **Automation** in the project and check whether they are still what you want.
