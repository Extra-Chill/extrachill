# Team Member Management

Manage team tiers across the multisite network. Each assigned tier maps to a WordPress role.

## Endpoints

### List Team Members

**Endpoint**: `GET /wp-json/extrachill/v1/admin/team-members`

**Purpose**: Retrieve a paginated list of network users with their team membership status.

**Permission**: Requires `manage_network_options` capability (network administrators only)

**Parameters**:
- `search` (string, optional) - Search term for username, email, or display name
- `page` (integer, optional) - Page number (default: 1)

**Response** (HTTP 200):
```json
{
  "users": [
    {
      "ID": 123,
      "user_login": "username",
      "user_email": "user@example.com",
      "is_team_member": true,
      "tier": "active"
    }
  ],
  "total": 45,
  "total_pages": 3
}
```

**Implementation Details**:
- `tier` is the assigned tier on the main site (`active`, `pending`, `alumni`, or `none`). `is_team_member` is true for active team members and super-admins.

**File**: `inc/routes/admin/team-members.php`

---

### Sync Team Members

**Endpoint**: `POST /wp-json/extrachill/v1/admin/team-members/sync`

**Purpose**: Re-grant the team role on every subsite for every user who already has it on the main blog. Useful after adding a new subsite to the network, or after manual role changes that should be propagated.

**Permission**: Requires `manage_network_options` capability

**Parameters**: None

**Response** (HTTP 200):
```json
{
  "total_team_users": 47,
  "sites_processed": 9
}
```

**Implementation Details**:
- Wraps the `extrachill/sync-team-members` ability registered by `extrachill-users`. Backed by `ec_users_grant_team_role()` from `extrachill-users`.

**File**: `inc/routes/admin/team-members.php`

---

### Manage Team Member Status

**Endpoint**: `PUT /wp-json/extrachill/v1/admin/team-members/{user_id}`

**Purpose**: Set the team tier for a specific user, network-wide.

**Permission**: Requires `manage_network_options` capability

**Parameters**:
- `user_id` (integer, required) - The user ID to manage
- `action` (string, required) - One of: `tier`, `force_add`, `force_remove`
- `tier` (string, required for `action: tier`) - One of: `active`, `pending`, `alumni`, `none`

**Request Example**:
```json
{
  "action": "tier",
  "tier": "pending"
}
```

**Response** (HTTP 200):
```json
{
  "message": "Team tier set to pending.",
  "user_id": 123,
  "tier": "pending",
  "is_team_member": false,
  "sites_added": [1, 2],
  "sites_removed": []
}
```

**Action Options**:

| Action | Effect |
|--------|--------|
| `tier` | Sets the requested tier and removes the other team roles on every site |
| `force_add` | Alias for `active` |
| `force_remove` | Alias for `none` |

**Error Responses**:
- `400` - Missing user_id or invalid action
- `404` - User not found
- `403` - Permission denied

**Implementation Details**:
- Wraps the `extrachill/manage-team-member` ability registered by `extrachill-users`. Other WordPress roles are unchanged.

**File**: `inc/routes/admin/team-members.php`

---

## Architecture Notes

**Source of truth**: The main-site role (`extra_chill_team`, `extra_chill_pending`, or `extra_chill_alumni`). Tier assignments replicate to other sites.

**Integration pattern**:
```php
// Check if user is a team member (via shim — recommended for forward-compat)
$is_team = function_exists( 'ec_is_team_member' ) && ec_is_team_member( $user_id );

// Studio access is broader than active team membership.
$can_use_studio = user_can( $user_id, 'access_studio' );
```

**Related Endpoints**:
- [User Management](../users/users.md) - Get user profile with team status
