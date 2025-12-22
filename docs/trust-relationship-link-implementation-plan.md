# Trust Relationship Invitation Link Implementation Plan

## Overview

This document outlines the implementation plan for a new trust relationship creation flow that allows location admins to generate shareable invitation links and QR codes to invite other locations to establish trust relationships.

### Current Approach
Currently, trust relationships are created by selecting from a dropdown list of all available locations (`availableLocations` in `Trust/Index.vue`). This approach:
- Requires knowing the exact name of the target location
- Doesn't scale well as the number of locations grows
- Doesn't allow external discovery

### Proposed Approach
Replace the dropdown selection with an invitation link flow:
1. Location admin generates a unique, time-limited invitation link with QR code
2. Admin shares the link/QR code with the target location
3. Target location accesses link, views inviting location details, and requests trust
4. Original admin receives notification and approves/rejects the request

---

## Analysis of Existing Patterns

### 1. Location Join Token System (`LocationJoinToken` model)

**Database Schema** (`location_join_tokens` table):
- `id`, `location_id`, `token` (64-char hex), `created_by_user_id`
- `expires_at`, `max_uses`, `uses_count`, `default_role`, `is_active`
- Indexes on `token`, `expires_at`, `is_active`

**Key Methods**:
- `generateToken()` - `bin2hex(random_bytes(32))` for 64-char hex string
- `isValid()` - Checks active, not expired, within use limit
- `scopeByToken()`, `scopeValid()`
- `getJoinUrl()` - Returns `/locations/join/{token}`

**Controller** (`LocationJoinController`):
- `store()` - Creates token with expiration, max_uses, default_role
- `show()` - Displays join page with location details
- `join()` - Processes the join request, creates pending join entry

### 2. Transfer Join Token System (`Transfer` model)

**Database Fields**:
- `join_token` (64-char), `join_token_expires_at`

**Key Methods**:
- `generateJoinToken()` - Same pattern as LocationJoinToken
- `getJoinUrl()` - Returns `/transfers/join/{token}`
- `scopeByJoinToken()` - Finds by token + checks expiration

**Route**: Public route `/transfers/join/{token}` that shows transfer details

### 3. Frontend QR Code Pattern (`Locations/Users/Index.vue`)

**Components Used**:
- `QrcodeVue` from `qrcode.vue` package
- Modal for displaying generated link + QR code
- Copy to clipboard for both URL and QR code image

**UI Flow**:
1. Admin clicks "Create Join Link" button
2. Modal appears with expiration/settings options
3. On submit, link is created and success modal shows URL + QR code
4. Admin can copy URL or QR code image

---

## Database Schema Changes

### New Table: `trust_relationship_invitation_tokens`

```sql
CREATE TABLE trust_relationship_invitation_tokens (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
    location_id BIGINT UNSIGNED NOT NULL,           -- Inviting location
    token VARCHAR(64) UNIQUE NOT NULL,              -- URL-safe token
    created_by_user_id BIGINT UNSIGNED NOT NULL,    -- Admin who created
    expires_at TIMESTAMP NOT NULL,                  -- Expiration time
    max_uses INT UNSIGNED NULL,                     -- null = single use (default 1)
    uses_count INT UNSIGNED DEFAULT 0,              -- Times used
    is_active BOOLEAN DEFAULT TRUE,                 -- Can be revoked
    created_at TIMESTAMP,
    updated_at TIMESTAMP,
    
    FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX (token, expires_at, is_active)
);
```

### Modify `trust_relationships` Table

Add new fields to track invitation-based creation:
```sql
ALTER TABLE trust_relationships ADD COLUMN invitation_token_id BIGINT UNSIGNED NULL;
ALTER TABLE trust_relationships ADD CONSTRAINT fk_invitation_token 
    FOREIGN KEY (invitation_token_id) REFERENCES trust_relationship_invitation_tokens(id) 
    ON DELETE SET NULL;
```

---

## API Endpoints

### New Routes (authenticated, within location context)

| Method | Route | Controller Method | Description |
|--------|-------|-------------------|-------------|
| POST | `/locations/{location}/trust-invitation-tokens` | `store` | Create invitation token |
| GET | `/locations/{location}/trust-invitation-tokens` | `index` | List active tokens |
| DELETE | `/locations/{location}/trust-invitation-tokens/{token}` | `destroy` | Revoke token |

### New Public Route (requires auth after viewing)

| Method | Route | Controller Method | Description |
|--------|-------|-------------------|-------------|
| GET | `/trust-invitations/{token}` | `show` | View invitation details |
| POST | `/trust-invitations/{token}/request` | `request` | Request trust relationship |

---

## Frontend Component Changes

### 1. Modify `resources/js/Pages/Locations/Trust/Index.vue`

**Current State**: Shows dropdown of `availableLocations` for creating trust requests

**Changes Needed**:
- Replace dropdown with "Generate Invitation Link" button
- Add invitation token creation modal (similar to join link modal)
- Add "Active Invitation Links" tab/section
- Add generated link display modal with QR code

**New Form Fields**:
```typescript
const invitationForm = useForm({
    expires_in_days: 7,    // Default 7 days
    max_uses: 1,           // Default single-use
});
```

### 2. Create New Page: `resources/js/Pages/Trust/Invitation.vue`

**Purpose**: Public-facing page when someone accesses an invitation link

**Props**:
```typescript
interface Props {
    token: string;
    invitingLocation: {
        id: number;
        name: string;
        description: string | null;
        contact_email: string | null;
        contact_phone: string | null;
    };
    expiresAt: string;
    isValid: boolean;
    error: string | null;
}
```

**UI Elements**:
- Inviting location details card
- "Request Trust Relationship" button
- Location selector (if user has multiple locations)
- Expiration notice

### 3. Notification Badge Updates

- Add pending trust requests count to header/navigation
- Link to `Trust/Requests.vue` for approval

---

## Security Considerations

### Token Security
1. **Token Generation**: Use `bin2hex(random_bytes(32))` for 64-character cryptographically secure tokens
2. **Token Expiration**: Default 7 days, configurable 1-30 days
3. **Single-Use Default**: Tokens default to single-use (`max_uses = 1`)
4. **Revocation**: Admins can revoke tokens anytime via `is_active = false`

### Authorization Checks

| Action | Required Permission |
|--------|---------------------|
| Create invitation token | `manageTrustRelationshipLifecycle` (owner/co_owner) |
| View invitation tokens | `manageTrustRelationshipLifecycle` (owner/co_owner) |
| Revoke invitation token | `manageTrustRelationshipLifecycle` (owner/co_owner) |
| View invitation page | Authenticated user |
| Request trust via invitation | `manageTrustRelationshipLifecycle` on requesting location |
| Approve/reject trust request | `manageTrustRelationshipLifecycle` on receiving location |

### Validation Rules
1. **Prevent Self-Invitation**: Cannot create trust relationship with same location
2. **Prevent Duplicates**: Check for existing relationship (pending/approved) before creating
3. **Token Validation**: Check `is_active`, `expires_at`, `uses_count < max_uses`
4. **Rate Limiting**: Consider limiting token creation (e.g., 10 per hour per location)

---

## Implementation Tasks

### Phase 1: Database & Model Layer (Complexity: Low)

| Task | Estimated Time | Description |
|------|----------------|-------------|
| 1.1 | 30 min | Create migration for `trust_relationship_invitation_tokens` table |
| 1.2 | 30 min | Create `TrustRelationshipInvitationToken` model with relationships, scopes |
| 1.3 | 15 min | Add `invitation_token_id` column to `trust_relationships` table |
| 1.4 | 15 min | Update `TrustRelationship` model with new relationship |
| 1.5 | 30 min | Create model factory for testing |

### Phase 2: Controller & Routes (Complexity: Medium)

| Task | Estimated Time | Description |
|------|----------------|-------------|
| 2.1 | 1 hour | Create `TrustInvitationTokenController` with CRUD methods |
| 2.2 | 45 min | Create `TrustInvitationController` for public invitation handling |
| 2.3 | 30 min | Add routes to `web.php` |
| 2.4 | 30 min | Add authorization checks using existing policies |

### Phase 3: Frontend Changes (Complexity: Medium-High)

| Task | Estimated Time | Description |
|------|----------------|-------------|
| 3.1 | 1.5 hours | Modify `Trust/Index.vue` - add invitation link generation UI |
| 3.2 | 1.5 hours | Create `Trust/Invitation.vue` - public invitation page |
| 3.3 | 45 min | Add QR code display modal with copy functionality |
| 3.4 | 30 min | Add active invitation tokens list/management section |

### Phase 4: Notifications (Complexity: Low)

| Task | Estimated Time | Description |
|------|----------------|-------------|
| 4.1 | 45 min | Create `TrustRelationshipRequestedNotification` |
| 4.2 | 30 min | Send notification when trust is requested via invitation |
| 4.3 | 30 min | Update notification preferences if needed |

### Phase 5: Testing (Complexity: Medium)

| Task | Estimated Time | Description |
|------|----------------|-------------|
| 5.1 | 1 hour | Unit tests for `TrustRelationshipInvitationToken` model |
| 5.2 | 1.5 hours | Feature tests for invitation token CRUD |
| 5.3 | 1.5 hours | Feature tests for invitation flow (view, request, approve) |
| 5.4 | 1 hour | Playwright E2E tests for full flow |

**Total Estimated Time**: ~13-15 hours

---

## Open Questions

1. **Deprecate Dropdown Selection?**
   - Should the existing dropdown approach be removed entirely, or kept as an alternative?
    please depricate now

2. **Token Reusability**
   - Should tokens be reusable (multiple locations can use pelas same link)?
   Default single-use, optional multi-use

3. **Invitation Message**
   - Should inviting location be able to include a custom message?
   No

4. **Auto-Approval Option**
   - Should there be an option to auto-approve requests from invitation links?
   No

5. **Email Notification on Token Creation?**
   - Currently no email needed (QR/link shared manually)
   Not yet, but could be added in future

---

## Testing Plan

### Unit Tests (`tests/Unit/TrustRelationshipInvitationTokenTest.php`)

```php
- test_token_generation_produces_64_char_hex_string
- test_is_valid_returns_true_for_active_unexpired_token
- test_is_valid_returns_false_for_inactive_token
- test_is_valid_returns_false_for_expired_token
- test_is_valid_returns_false_when_uses_exceeded
- test_increment_uses_updates_count
- test_deactivate_sets_is_active_false
- test_get_invitation_url_returns_correct_format
```

### Feature Tests (`tests/Feature/TrustInvitationTokenTest.php`)

```php
// Token Creation
- test_owner_can_create_invitation_token
- test_co_owner_can_create_invitation_token
- test_admin_cannot_create_invitation_token
- test_member_cannot_create_invitation_token
- test_token_creation_validates_expiration_range
- test_token_creation_defaults_to_single_use

// Token Management
- test_owner_can_view_invitation_tokens
- test_owner_can_revoke_invitation_token
- test_cannot_revoke_already_used_token (optional)

// Invitation Flow
- test_authenticated_user_can_view_invitation_page
- test_unauthenticated_user_redirected_to_login
- test_expired_token_shows_error
- test_revoked_token_shows_error
- test_used_token_shows_error

// Trust Request via Invitation
- test_can_request_trust_via_valid_invitation
- test_cannot_request_trust_for_same_location
- test_cannot_request_trust_when_relationship_exists
- test_request_creates_pending_relationship
- test_request_sends_notification_to_inviting_location
- test_uses_count_incremented_after_request
```

### Integration/E2E Tests (`tests/playwright/trust-invitation.spec.ts`)

```typescript
- test_full_invitation_flow_from_creation_to_approval
- test_invitation_link_shows_qr_code
- test_copy_link_functionality
- test_invitation_page_displays_location_details
- test_request_trust_from_invitation_page
- test_approve_trust_request_from_notification
```

### Manual QA Scenarios

1. **Happy Path**: Create link → Share → Request → Approve → Verify relationship
2. **Expired Link**: Create link → Wait/simulate expiration → Verify error
3. **Revoked Link**: Create link → Revoke → Verify error when accessed
4. **Duplicate Request**: Request trust → Try to request again → Verify error
5. **Self-Request**: Try to use own invitation link → Verify prevented
6. **Multi-Use Token**: Create with max_uses=5 → Use 5 times → Verify 6th fails
7. **QR Code Scan**: Scan QR with mobile → Verify redirects correctly

---

## Edge Cases to Handle

### Token Lifecycle
| Edge Case | Handling |
|-----------|----------|
| Token accessed after expiration | Show friendly error, suggest contacting admin |
| Token revoked while user on page | Check validity on submit, show error if invalid |
| Token at max uses | Show "invitation no longer available" message |
| Token deleted from database | 404 with friendly message |

### Trust Relationship
| Edge Case | Handling |
|-----------|----------|
| Relationship already exists (any status) | Show existing status, don't create duplicate |
| Pending request already exists | Show "request pending" status |
| User has no locations with admin rights | Show "no eligible locations" message |
| User is member of inviting location | Prevent self-trust, show appropriate message |
| Inviting location deleted | Token becomes invalid, show error |

### Permission Edge Cases
| Edge Case | Handling |
|-----------|----------|
| Token creator loses admin role | Token remains valid (created when had permission) |
| Requester loses admin role after request | Request remains pending, approval still works |
| Global admin creates token | Works normally (has all permissions) |

### Concurrent Operations
| Edge Case | Handling |
|-----------|----------|
| Two users use same token simultaneously | Use database transaction + lock for uses_count |
| Token revoked during request submission | Validate token in transaction, rollback if invalid |

---

## File Changes Summary

### New Files
- `database/migrations/XXXX_create_trust_relationship_invitation_tokens_table.php`
- `database/migrations/XXXX_add_invitation_token_id_to_trust_relationships_table.php`
- `app/Models/TrustRelationshipInvitationToken.php`
- `app/Http/Controllers/TrustInvitationTokenController.php`
- `app/Http/Controllers/TrustInvitationController.php`
- `resources/js/Pages/Trust/Invitation.vue`
- `database/factories/TrustRelationshipInvitationTokenFactory.php`
- `app/Notifications/TrustRelationshipRequestedNotification.php` (if not existing)
- `tests/Unit/TrustRelationshipInvitationTokenTest.php`
- `tests/Feature/TrustInvitationTokenTest.php`
- `tests/playwright/trust-invitation.spec.ts`

### Modified Files
- `routes/web.php` - Add new routes
- `resources/js/Pages/Locations/Trust/Index.vue` - Add invitation link UI
- `app/Models/TrustRelationship.php` - Add invitation_token relationship
- `app/Policies/LocationPolicy.php` - May need new method for invitation management (or reuse existing)

---

## Approval Checklist

Before proceeding with implementation, please confirm:

- [ ] Database schema approach is acceptable
- [ ] Default token settings (7 days, single-use) are appropriate
- [ ] Keep existing dropdown as fallback vs. remove entirely
- [ ] Custom message field needed for invitations?
- [ ] Auto-approval option needed?
- [ ] Any additional security requirements?

---

*Document created: 2024-12-22*
*Status: Awaiting review and approval*

