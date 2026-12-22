# Android team activity

Use the existing JWT in the Authorization bearer header for every request, including audio playback. Send an Accept header of application/json for JSON responses.

The Android sidebar at `POST /api/v1/sidebar` includes **Team Management** for superadmins, team leads and salespeople on a team. Salespeople can view rosters for teams they belong to or lead. The project field is null if the project is disabled or unassigned to them. Only superadmins and the respective team lead can access activity and recordings.

## Teams and salespeople

`GET /api/v1/teams` returns `data.read_only` and `data.teams`. Each team has an ID, name, project, team_lead and members. Each member has an ID and name. Hide edit and assignment actions when read_only is true. Superadmins can use existing lead update and assignment endpoints.

Only superadmins can change teams. Replace 12 with the team ID.

- `POST /api/v1/teams` creates a team and returns 201 with `data.id`.
- `POST /api/v1/teams/12/update` updates a team and returns 200.
- `POST /api/v1/teams/12/delete` or `DELETE /api/v1/teams/12` deletes a team and returns 200.

Create and update require the first three fields in this example.

```json
{"name":"East sales","project_id":3,"team_lead_id":8,"members":[10,11]}
```

Include `members` to replace the roster, send `[]` to clear it, or omit it to keep existing members. Exclude the team lead and superadmins.

Skip activity requests for teams whose project is null. An empty members array means the roster is empty.

## Activity

`GET /api/v1/teams/12/activity?tab=calls&member=45&page=1`

All query parameters are optional. Replace 12 with the selected team ID.

| Parameter | Values |
| --- | --- |
| tab | timeline (default), calls, responses, follow-ups, assignments, leads |
| member | Salesperson ID from the selected roster |
| lead_id | Limit results to one lead |
| page | Starts at 1, with 25 items per page |

Read `data.items`, `current_page`, `last_page`, `per_page` and `total` from the data object. Results are newest first. Each item includes id, member_id, member_name, lead_id, lead_name and created_at.

- Timeline, calls and follow-ups show activity by roster members. Assignments show transfers to members. Event fields include event_type, message, call_outcome, phone, follow_up_date and lead_response_id.
- Leads show current assignments with status, type, visit_status, visit_date and follow_up_date.
- Responses include note and a nullable recording_url. Stream the URL using the authenticated player. Avoid caching private audio. Membership is checked again on playback.

Handle 401 by refreshing authentication. A 403 indicates insufficient access. On 404 refresh the roster and clear stale activity. A 422 indicates invalid filters.
