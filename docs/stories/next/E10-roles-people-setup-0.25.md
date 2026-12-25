# E10: Roles, people and setup (release 0.25)

The first part of `E09-rest-0.25.md`. Each story is built and tested by itself.

## S-1785 Roles and their rights on a screen

Persona: an administrator who sets up the company and is no programmer.

User story: As an administrator, I want to see in plain words what each role may do, change it, and make roles of my own, so that everybody has what they need and nobody more.

Requirements: PRD-CORE-02, PRD-CORE-03, PRD-ONB-09 (without the preview, see S-1786), PRD-CFG-01, WRK-5.

```gherkin
Scenario: What a role may do
  When an administrator opens Admin > Roles
  Then every role stands there with a sentence what it is for, how many people have it and whether it asks for a second factor
  And a role shows its rights in groups, each with a name and an explanation, and a hint where a right is risky

Scenario: All roles beside each other
  When the administrator chooses the matrix
  Then each row is a right and each column a role

Scenario: Change what a role may do
  Given a fresh confirmation
  When rights are given or taken and saved
  Then they count at the next click of everybody who has the role, and the audit log names them

Scenario: Nobody gives what they do not have
  Given a person who manages roles but holds no right to issue invoices
  When they give this right to a role, or change a role that has it
  Then it is refused

Scenario: The company does not lock itself out
  Then the administrator role keeps the right to manage roles, and shipped roles cannot be deleted

Scenario: A role of the company
  When the administrator copies a role under another name
  Then it has the same rights and can be given to people
  And it can be deleted once nobody has it

Scenario: Costs, rates and salaries
  Then the rights that open costs, rates, amounts and budgets stand in a group of their own, first in every role, with who holds them
  And no new role has one of them by itself

Scenario: Roles in projects
  Then the roles of a project are on the same page, with their rights in the project

Scenario: New companies
  Then they also have the roles service agent and product owner
```

Fields with money are protected by rights of their own (`rates.view_cost`, `rates.view_sales`, `service_reports.view_amounts`, `projects.budget.view`), and no module declares other protected fields. So the page has no second table of fields; own fields of projects keep their restriction to people.

## S-1786 See the program as a role or a person

Persona: an administrator who wants to know whether a role is set up right.

User story: As an administrator, I want to walk through the program as a role or a person sees it, so that I find what is missing or too much before they do.

Requirement: PRD-ONB-09.

```gherkin
Scenario: Look as a role
  When an administrator starts the preview of a role
  Then menus and pages show what this role may see, a bar at the top says so, and one click ends it

Scenario: Look as a person
  When the administrator starts the preview of a person
  Then the rights and projects of this person count
  But pages about oneself keep showing the administrator's own data: a preview never opens the own week, absences or messages of somebody else; approval and team pages show what the administrator may see anyway

Scenario: Only looking
  Given a preview
  Then nothing can be saved, sent or issued, and no right counts that the administrator does not have
  And the audit log says who looked as whom and when
```
