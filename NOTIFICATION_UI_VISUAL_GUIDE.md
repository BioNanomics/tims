# Notification UI - Visual Guide

## Overview
This guide shows the visual changes made to the notification system.

## 1. Unread Notification Badge in Navigation

### Desktop Navigation
```
┌─────────────────────────────────────────────────────────────┐
│  TIMS Logo   Dashboard   Location ▼   Notifications [3]    │
│                                                      ↑       │
│                                    Badge appears inline     │
└─────────────────────────────────────────────────────────────┘
```

**Features**:
- Red circular badge appears inline after "Notifications" text
- Shows count of unread notifications (e.g., "3")
- Displays "99+" for counts over 99
- Badge disappears when count is 0
- Updates automatically when notifications are marked as read
- Proper spacing with gap-2 (0.5rem) between text and badge

### Mobile Navigation
```
┌─────────────────────────────────┐
│  ☰  TIMS Logo                   │
└─────────────────────────────────┘
    ↓ (when menu is open)
┌─────────────────────────────────┐
│  Dashboard                      │
│  Notifications              [3] │
│  Admin                          │
│  ─────────────────────────      │
│  Location 1                     │
│  Location 2                     │
└─────────────────────────────────┘
```

**Features**:
- Badge appears inline with "Notifications" text
- Aligned to the right side
- Same red styling as desktop
- Touch-friendly size

## 2. Clickable Notifications

### Before (Plain Text)
```
┌────────────────────────────────────────────────────────┐
│  Low Stock Alert                    [Mark as Read]     │
│  Low stock alert for Screws (Qty: 4)                   │
│  12/25/2024, 10:30 AM                                  │
└────────────────────────────────────────────────────────┘
```
- Not clickable
- User must manually navigate to item page

### After (Clickable)
```
┌────────────────────────────────────────────────────────┐
│  ┌──────────────────────────────────┐                  │
│  │ Low Stock Alert                  │  [Mark as Read]  │
│  │ Low stock alert for Screws...    │                  │
│  │ 12/25/2024, 10:30 AM             │                  │
│  └──────────────────────────────────┘                  │
│         ↑ Entire area is clickable                     │
│         Hover shows gray background                    │
└────────────────────────────────────────────────────────┘
```
- Entire notification content is clickable
- Hover effect shows gray background
- Clicking marks as read AND navigates to item page
- "Mark as Read" button still available for marking without navigating

## 3. Notification States

### Unread Notification (Blue Background)
```
┌────────────────────────────────────────────────────────┐
│  ┌──────────────────────────────────┐                  │
│  │ 🔵 Transfer Approved             │  [Mark as Read]  │
│  │ Transfer approved by Location A  │                  │
│  │ 12/25/2024, 2:15 PM              │                  │
│  └──────────────────────────────────┘                  │
│  Blue background indicates unread                      │
└────────────────────────────────────────────────────────┘
```

### Read Notification (White Background)
```
┌────────────────────────────────────────────────────────┐
│  ┌──────────────────────────────────┐                  │
│  │ Access Request                   │                  │
│  │ New access request from User X   │                  │
│  │ 12/24/2024, 9:00 AM              │                  │
│  └──────────────────────────────────┘                  │
│  White background indicates read                       │
└────────────────────────────────────────────────────────┘
```

## 4. Mobile Notification Layout

### Unread Notification
```
┌─────────────────────────────────┐
│ ┌─────────────────────────────┐ │
│ │ Low Stock Alert             │ │
│ │ Low stock alert for...      │ │
│ │ 12/25/2024, 10:30 AM        │ │
│ └─────────────────────────────┘ │
│ ┌─────────────────────────────┐ │
│ │    Mark as Read             │ │
│ └─────────────────────────────┘ │
└─────────────────────────────────┘
```
- Top area is clickable (navigates to item)
- Bottom button marks as read without navigating
- Full-width button for easy tapping

### Read Notification
```
┌─────────────────────────────────┐
│ ┌─────────────────────────────┐ │
│ │ Transfer Approved           │ │
│ │ Transfer approved by...     │ │
│ │ 12/25/2024, 2:15 PM         │ │
│ └─────────────────────────────┘ │
│         Read                    │
└─────────────────────────────────┘
```
- Still clickable to navigate
- Shows "Read" status instead of button

## 5. User Interaction Flow

### Scenario 1: User has unread notifications
```
1. User sees badge: "Notifications [3]"
   ↓
2. User clicks "Notifications" link
   ↓
3. User sees list of 3 unread notifications (blue background)
   ↓
4. User clicks on first notification
   ↓
5. Notification is marked as read
   ↓
6. User is navigated to the item/transfer/etc. page
   ↓
7. Badge updates to: "Notifications [2]"
```

### Scenario 2: User wants to mark as read without navigating
```
1. User sees notification
   ↓
2. User clicks "Mark as Read" button
   ↓
3. Notification background changes to white
   ↓
4. User stays on notifications page
   ↓
5. Badge count decreases
```

### Scenario 3: User clicks on already-read notification
```
1. User sees read notification (white background)
   ↓
2. User clicks on notification
   ↓
3. User is immediately navigated to the page
   ↓
4. No API call needed (already marked as read)
```

## 6. Badge Count Examples

```
No unread:     Notifications
1 unread:      Notifications [1]
5 unread:      Notifications [5]
99 unread:     Notifications [99]
100+ unread:   Notifications [99+]
```

## 7. Notification Types and Their Links

| Notification Type | Navigates To |
|------------------|--------------|
| Low Stock Alert | Item details page |
| Transfer Request | Transfer details page |
| Transfer Approved | Transfer details page |
| Transfer Rejected | Transfer details page |
| Access Request | Access requests page |
| Checkout Overdue | Item details page |
| Trust Request | Trust relationships page |
| Global Vendor Request | Admin vendor requests page |
| Global Vendor Approved | Vendor details page |
| Global Vendor Rejected | Vendor details page |
| Member Invitation | Invitation acceptance page |
| Trust Balance Adjustment Request | Trust balance page |
| Trust Balance Adjustment Approved | Trust page |
| Trust Balance Adjustment Rejected | Trust page |

## 8. Accessibility Features

- ✅ Semantic HTML (buttons for clickable elements)
- ✅ Keyboard navigation support
- ✅ Clear hover states
- ✅ Minimum 44px touch targets on mobile
- ✅ High contrast badge (red on white)
- ✅ Clear visual distinction between read/unread

## 9. Responsive Design

### Desktop (≥640px)
- Badge positioned absolutely in top-right
- Horizontal layout with "Mark as Read" on the right
- Hover effects enabled

### Mobile (<640px)
- Badge inline with text
- Vertical layout with full-width buttons
- Touch-optimized spacing
- No hover effects (touch-based)

