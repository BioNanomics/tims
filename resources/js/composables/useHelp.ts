/**
 * Help System Composable
 * 
 * Provides context-aware help content based on the current route.
 * Centralized help content management for the TIMS application.
 */

export interface HelpSection {
    title: string;
    content: string;
    items?: string[];
}

export interface RelatedLink {
    label: string;
    routeName: string;
    description?: string;
}

export interface HelpContent {
    title: string;
    description: string;
    sections: HelpSection[];
    relatedLinks?: RelatedLink[];
}

/**
 * Get help content for a specific route
 */
export function getHelpContent(routeName: string): HelpContent {
    // Normalize route name for matching
    const normalizedRoute = routeName || '';
    
    // Check for exact matches first
    if (helpContentMap[normalizedRoute]) {
        return helpContentMap[normalizedRoute];
    }
    
    // Check for pattern matches (e.g., 'locations.items.*' matches 'locations.items.index')
    for (const [pattern, content] of Object.entries(helpContentMap)) {
        if (pattern.endsWith('.*') && normalizedRoute.startsWith(pattern.slice(0, -2))) {
            return content;
        }
    }
    
    // Return fallback content
    return fallbackContent;
}

/**
 * Help content mapped to route names
 */
const helpContentMap: Record<string, HelpContent> = {
    'dashboard': {
        title: 'Dashboard',
        description: 'Your central hub for managing inventory, transfers, and notifications across all your locations.',
        sections: [
            {
                title: 'Quick Actions',
                content: 'The dashboard provides quick access to your most common tasks:',
                items: [
                    'View recent activity across all locations',
                    'Access your locations and their inventory',
                    'Check pending notifications and action items',
                    'Search for items across all locations',
                ],
            },
            {
                title: 'Getting Started',
                content: 'New to TIMS? Here are the first steps:',
                items: [
                    'Create or join a location to start managing inventory',
                    'Add items to your location\'s inventory',
                    'Set up trust relationships with other locations for transfers',
                    'Configure notification preferences',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Notifications', routeName: 'notifications.index', description: 'View all notifications' },
        ],
    },
    
    'locations.items.*': {
        title: 'Inventory Management',
        description: 'Manage your location\'s inventory items, track quantities, and organize by categories.',
        sections: [
            {
                title: 'Managing Items',
                content: 'Keep track of all items in your location:',
                items: [
                    'Add new items with details like name, quantity, and category',
                    'Edit item information and update quantities',
                    'Organize items using categories and storage locations',
                    'Import multiple items at once using CSV files',
                    'Use Perform Inventory to reconcile counted quantities for multiple items',
                ],
            },
            {
                title: 'Item Details',
                content: 'Each item can include:',
                items: [
                    'Name, SKU, and category',
                    'Quantity on hand and restock thresholds',
                    'Vendor information and purchase details',
                    'Storage location within your facility',
                    'Custom notes and metadata',
                ],
            },
            {
                title: 'Adjusting Quantity vs. Checking Out',
                content: 'Two different ways to change item quantities - choose the right one:',
                items: [
                    'Adjust Quantity: For permanent inventory changes (receiving stock, removing damaged items, inventory corrections)',
                    'Checkout: For temporary loans where items will be returned (lending to team members, borrowing equipment)',
                    'Adjustments immediately update your on-hand quantity with no expectation of return',
                    'Checkouts reduce available quantity but track who has the item and when it\'s due back',
                    'When items are checked back in, they automatically return to inventory',
                    'Use adjustments for consumables or permanent changes; use checkouts for durable items being borrowed',
                ],
            },
            {
                title: 'Performing Inventory Counts',
                content: 'Inventory managers and admins can reconcile physical counts across many items:',
                items: [
                    'Click Perform Inventory from the Items page to enter counted quantities',
                    'Use search, categories, vendors, storage locations, stock status, and custom field filters to focus the count',
                    'Entered counts are preserved while paging or changing filters during the session',
                    'Saving applies every populated count, including rows that are no longer visible',
                    'TIMS adds checked-out quantities to the counted quantity and records an Inventory Count transaction for each saved item',
                ],
            },
            {
                title: 'Inventory Freshness',
                content: 'Use Inventory Freshness filters to find items that need a recent physical count:',
                items: [
                    'Filter for items not inventoried in longer than 30 days, 90 days, 6 months, or 1 year',
                    'Items that have never had an Inventory Count are included in every freshness filter',
                    'The filter is available on both the Items page and the Perform Inventory page',
                    'Combine freshness with other filters to count a specific category, vendor, or storage area',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
            { label: 'Transfers', routeName: 'locations.transfers.index', description: 'Transfer items between two locations' },
            { label: 'Checkouts', routeName: 'locations.checkouts.index', description: 'Manage item checkouts and returns' },
        ],
    },
    
    'locations.vendors.*': {
        title: 'Vendor Management',
        description: 'Track vendors, suppliers, and their contact information for your location.',
        sections: [
            {
                title: 'Managing Vendors',
                content: 'Keep organized records of your suppliers:',
                items: [
                    'Add vendors with contact details and preferences',
                    'Mark preferred vendors for quick reference',
                    'Track vendor-specific notes and history',
                    'Link vendors to inventory items',
                ],
            },
            {
                title: 'Global vs Local Vendors',
                content: 'TIMS supports two types of vendors:',
                items: [
                    'Local vendors: Specific to your location only',
                    'Global vendors: Shared across all locations (requires admin approval)',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },

    'vendors.show': {
        title: 'Global Vendor Details',
        description: 'View comprehensive information about a global vendor and all items sourced from them across your locations.',
        sections: [
            {
                title: 'What is a Global Vendor?',
                content: 'Global vendors are shared across all locations in TIMS:',
                items: [
                    'Available to all locations for consistent vendor information',
                    'Requires admin approval to create or modify',
                    'Ensures standardized vendor data across your organization',
                    'Prevents duplicate vendor entries for the same supplier',
                ],
            },
            {
                title: 'Shared vs. Private Information',
                content: 'Global vendors have both shared and location-specific data:',
                items: [
                    'Shared Information: Name, website, customer service contacts, and sales contacts are visible to all locations',
                    'Private Notes: Each location can maintain their own private notes about the vendor (not visible to other locations)',
                    'Private Contacts: Each location can add their own vendor contacts (account reps, local sales, etc.) that remain private',
                    'Only location admins can view and edit private notes and contacts for their location',
                    'This allows locations to maintain confidential vendor relationships while sharing basic vendor information',
                ],
            },
            {
                title: 'Vendor Information',
                content: 'View key details about the vendor:',
                items: [
                    'Vendor name and website (shared globally)',
                    'Customer service and sales contact information (shared globally)',
                    'Location-specific notes (private to your location)',
                    'Location-specific contacts (private to your location)',
                    'All items sourced from this vendor',
                ],
            },
            {
                title: 'Cross-Location Item View',
                content: 'See all items from this vendor across your locations:',
                items: [
                    'View items from this vendor in all locations you have access to',
                    'See which locations use this vendor',
                    'Check current quantities and prices at each location',
                    'Click on items to view full details',
                    'Click on locations to navigate to that location',
                ],
            },
            {
                title: 'Using Global Vendor Information',
                content: 'Make the most of global vendor data:',
                items: [
                    'Compare prices for the same item across different locations',
                    'Identify which locations purchase from this vendor',
                    'Coordinate bulk purchases across locations',
                    'Standardize vendor relationships organization-wide',
                    'Maintain private vendor contacts and notes specific to your location',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },
    
    'locations.transfers.*': {
        title: 'Transfer Management',
        description: 'Send and receive inventory items between trusted locations.',
        sections: [
            {
                title: 'Creating Transfers',
                content: 'Transfer items to other locations:',
                items: [
                    'Select items and quantities to transfer',
                    'Choose a trusted location as the recipient',
                    'Optionally charge for the transfer value',
                    'Track transfer status and history',
                ],
            },
            {
                title: 'Transfer Workflow',
                content: 'Transfers follow a multi-step process:',
                items: [
                    'Sender creates and submits transfer request',
                    'Recipient reviews and approves/rejects',
                    'Items are moved between locations upon approval',
                    'Trust balances are updated if charging is enabled',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },

    'locations.trust-relationships.*': {
        title: 'Trust Relationships',
        description: 'Manage trusted connections with other locations to enable inventory transfers and sharing.',
        sections: [
            {
                title: 'What are Trust Relationships?',
                content: 'Trust relationships allow locations to collaborate and share inventory:',
                items: [
                    'Establish secure connections between locations',
                    'Enable inventory transfers between trusted partners',
                    'Control who can request items from your location',
                    'Track all interactions with trusted locations',
                ],
            },
            {
                title: 'Trust Balances',
                content: 'Trust balances track the value exchanged between locations:',
                items: [
                    'Each relationship maintains a running balance',
                    'Positive balance: they owe you for items transferred',
                    'Negative balance: you owe them for items received',
                    'Balances update automatically when transfers are charged',
                    'View balance history to track all transactions',
                ],
            },
            {
                title: 'Managing Relationships',
                content: 'Control your trusted connections:',
                items: [
                    'Send trust requests to other locations',
                    'Review and approve incoming trust requests',
                    'Remove relationships when no longer needed',
                    'Monitor transfer activity with each partner',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Transfers', routeName: 'locations.transfers.index', description: 'Transfer items between locations' },
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },

    'locations.checkouts.*': {
        title: 'Item Checkouts',
        description: 'Track items borrowed from your location and manage returns.',
        sections: [
            {
                title: 'What are Checkouts?',
                content: 'Checkouts allow you to loan items temporarily:',
                items: [
                    'Lend items to team members or other users',
                    'Track who has borrowed items and when',
                    'Set expected return dates for accountability',
                    'Monitor overdue items that need to be returned',
                ],
            },
            {
                title: 'Checking Out Items',
                content: 'To checkout an item from your inventory:',
                items: [
                    'Navigate to the item you want to loan',
                    'Click "Checkout" and select the borrower',
                    'Specify the quantity being loaned',
                    'Set an expected return date (optional)',
                    'Add notes about the checkout if needed',
                ],
            },
            {
                title: 'Checking In Items',
                content: 'When items are returned:',
                items: [
                    'Find the active checkout in your checkouts list',
                    'Click "Check In" to return the item',
                    'Verify the quantity being returned',
                    'Items are automatically added back to inventory',
                    'Checkout history is preserved for record-keeping',
                ],
            },
            {
                title: 'Managing Checkouts',
                content: 'Keep track of all loaned items:',
                items: [
                    'View all active checkouts in one place',
                    'Filter by overdue items to follow up',
                    'See checkout history for accountability',
                    'Monitor which items are frequently borrowed',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Items', routeName: 'locations.items.index', description: 'View all items in this location' },
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },

    'locations.categories.*': {
        title: 'Categories',
        description: 'Organize your inventory with hierarchical categories for easy browsing and filtering.',
        sections: [
            {
                title: 'What are Categories?',
                content: 'Categories help you organize and find items quickly:',
                items: [
                    'Group similar items together (e.g., Motors, Sensors, Fasteners)',
                    'Create hierarchical structures with parent and child categories',
                    'Filter your inventory by category to find items faster',
                    'Standardize organization across your location',
                ],
            },
            {
                title: 'Hierarchical Organization',
                content: 'Build a category tree that matches your needs:',
                items: [
                    'Create top-level categories for broad groups (e.g., Electronics, Mechanical)',
                    'Add subcategories for more specific groupings (e.g., Electronics > Motors)',
                    'Nest categories multiple levels deep for detailed organization',
                    'Drag and drop to reorder categories and change hierarchy',
                    'Move categories to different parents as your needs evolve',
                ],
            },
            {
                title: 'Using Categories',
                content: 'Categories make inventory management easier:',
                items: [
                    'Assign categories when creating or editing items',
                    'Filter the items list by category to see specific groups',
                    'View all items in a category and its subcategories',
                    'See item counts for each category at a glance',
                    'Use categories in reports and analytics',
                ],
            },
            {
                title: 'Custom Fields',
                content: 'Add category-specific custom fields to capture additional information:',
                items: [
                    'Define custom fields that apply to all items in a category',
                    'Choose field types: text, number, date, dropdown, or checkbox',
                    'Custom fields are inherited by subcategories',
                    'Items automatically show relevant custom fields based on their category',
                    'Use custom fields to track category-specific details (e.g., motor RPM, sensor range)',
                ],
            },
            {
                title: 'Best Practices',
                content: 'Tips for effective category management:',
                items: [
                    'Start with broad categories and add detail as needed',
                    'Keep category names clear and descriptive',
                    'Avoid creating too many levels (2-3 levels is usually sufficient)',
                    'Review and reorganize categories periodically',
                    'Consider how team members will search for items',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Items', routeName: 'locations.items.index', description: 'View and manage items' },
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },

    'locations.shopping-list.*': {
        title: 'Shopping List',
        description: 'Track items that need to be purchased and create purchase orders from your shopping list.',
        sections: [
            {
                title: 'What is the Shopping List?',
                content: 'The shopping list helps you track items that need to be ordered:',
                items: [
                    'Add items you need to purchase with quantities and notes',
                    'Include vendor information and product URLs for easy ordering',
                    'Set "needed by" dates to prioritize urgent purchases',
                    'Create purchase orders directly from selected shopping list items',
                ],
            },
            {
                title: 'Adding Items to Shopping List',
                content: 'Keep track of what needs to be ordered:',
                items: [
                    'Click "Add Item" to add a new item to the shopping list',
                    'Enter item name, quantity, and optional notes',
                    'Select a vendor if known (or add a new vendor)',
                    'Add a product URL for quick reference when ordering',
                    'Set a "needed by" date for time-sensitive items',
                    'Items can be linked to existing inventory items or added as free text',
                ],
            },
            {
                title: 'Creating Purchase Orders',
                content: 'Convert shopping list items into purchase orders (Inventory Manager and above):',
                items: [
                    'Select items from the shopping list using checkboxes',
                    'Click "Create Order from Selected" to generate a purchase order',
                    'Items are automatically grouped by vendor',
                    'Shopping list items are removed once added to a purchase order',
                    'Track the purchase order through ordering, receiving, and completion',
                ],
            },
            {
                title: 'Permission Levels',
                content: 'Different roles have different access to shopping list features:',
                items: [
                    'Members: Can view shopping list and add items, but cannot delete items or create purchase orders',
                    'Inventory Managers: Can view, add, delete items, and create purchase orders',
                    'Admins: Full access to all shopping list features',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Purchase Orders', routeName: 'locations.purchase-orders.index', description: 'View and manage purchase orders' },
            { label: 'Vendors', routeName: 'locations.vendors.index', description: 'Manage vendors' },
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },

    'locations.purchase-orders.*': {
        title: 'Purchase Orders',
        description: 'Create, track, and receive purchase orders for your location inventory.',
        sections: [
            {
                title: 'What are Purchase Orders?',
                content: 'Purchase orders help you track items being ordered from vendors:',
                items: [
                    'Create orders from shopping list items or manually',
                    'Track order status from draft through received',
                    'Record order dates, tracking numbers, and confirmation files',
                    'Receive items and automatically update inventory',
                    'Maintain a complete history of all purchases',
                ],
            },
            {
                title: 'Creating Purchase Orders',
                content: 'Start a new purchase order (Inventory Manager and above):',
                items: [
                    'Create from shopping list: Select items and click "Create Order from Selected"',
                    'Create manually: Click "Create Purchase Order" and add items',
                    'Select vendor and enter order date',
                    'Add items with quantities and unit costs',
                    'Upload order confirmation files (PDF, images)',
                    'Save as draft or mark as ordered immediately',
                ],
            },
            {
                title: 'Order Workflow',
                content: 'Purchase orders progress through several statuses:',
                items: [
                    'Draft: Order is being prepared, can be edited',
                    'Ordered: Order has been placed with vendor, can still be edited',
                    'Partially Received: Some items have been received, cannot be edited',
                    'Received: All items received, order is complete',
                    'Cancelled: Order was cancelled, no items received',
                ],
            },
            {
                title: 'Receiving Items',
                content: 'Process incoming shipments (Inventory Manager and above):',
                items: [
                    'Open the purchase order and click "Receive Items"',
                    'Enter quantities received for each item',
                    'Items linked to inventory are automatically added to stock',
                    'Partial receives are supported - receive items as they arrive',
                    'Order status updates automatically based on received quantities',
                    'Complete transaction history is maintained',
                ],
            },
            {
                title: 'Managing Orders',
                content: 'Track and organize your purchase orders:',
                items: [
                    'Filter by status: Draft, Ordered, Partially Received, Received, Cancelled',
                    'Search by order number, vendor, or item name',
                    'View order details including items, costs, and tracking',
                    'Download order confirmation files',
                    'Edit draft and ordered purchase orders',
                    'Cancel orders that are no longer needed',
                ],
            },
            {
                title: 'Permission Levels',
                content: 'Different roles have different access to purchase orders:',
                items: [
                    'Members: Can view purchase orders and download confirmations (read-only access)',
                    'Inventory Managers: Can create, edit, receive, and cancel purchase orders',
                    'Admins: Full access to all purchase order features',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Shopping List', routeName: 'locations.shopping-list.index', description: 'View shopping list' },
            { label: 'Vendors', routeName: 'locations.vendors.index', description: 'Manage vendors' },
            { label: 'Items', routeName: 'locations.items.index', description: 'View inventory items' },
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },

    'locations.storage-locations.*': {
        title: 'Storage Locations',
        description: 'Track the physical location of items within your facility for quick retrieval.',
        sections: [
            {
                title: 'What are Storage Locations?',
                content: 'Storage locations help you track where items are physically stored:',
                items: [
                    'Record the exact physical location of items in your facility',
                    'Find items quickly by knowing their shelf, bin, or room location',
                    'Organize your physical space to match your inventory system',
                    'Reduce time spent searching for items',
                ],
            },
            {
                title: 'Storage Location Modes',
                content: 'Choose how storage locations work for your location:',
                items: [
                    'Freeform Mode: Storage locations are hand-typed on item creation/editing',
                    'Hierarchical Mode: A predefined tree of storage locations to choose from is assigned to items',
                    'Both: Users can choose to select from predefined locations or enter a custom location',
                    'Change modes at any time based on your needs',
                ],
            },
            {
                title: 'Creating Storage Locations',
                content: 'Set up storage locations that match your facility:',
                items: [
                    'Use descriptive names (e.g., "Shelf A-3", "Bin 12", "Electronics Cabinet")',
                    'Add optional descriptions for additional context',
                    'Create as many storage locations as needed',
                    'Reorder storage locations to match your physical layout',
                ],
            },
            {
                title: 'Assigning Items to Storage Locations',
                content: 'Keep track of where items are stored:',
                items: [
                    'Assign storage locations when creating new items',
                    'Update storage locations when items are moved',
                    'View all items in a specific storage location',
                    'Filter the items list by storage location',
                    'Leave storage location blank if not yet stored (in Optional mode)',
                ],
            },
            {
                title: 'Best Practices',
                content: 'Tips for effective storage location management:',
                items: [
                    'Use a consistent naming convention (e.g., "Room-Shelf-Bin")',
                    'Label physical locations to match your system',
                    'Update storage locations immediately when moving items',
                    'Group similar items in nearby storage locations',
                    'Consider using Required mode for high-value or critical items',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Items', routeName: 'locations.items.index', description: 'View and manage items' },
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },

    'locations.users.*': {
        title: 'User & Member Management',
        description: 'Manage members, control access, and assign roles for your location.',
        sections: [
            {
                title: 'Adding Members to Your Location',
                content: 'Two ways to add members to your location - choose the right method for your situation:',
                items: [
                    'Add Member: Enter an email address and assign a role. If the email exists in TIMS, the user is added immediately. If not, an invitation email is sent automatically. The system handles everything for you - no need to know if they have an account or not. Invitations expire in 7 days.',
                    'Create Join Link: Create a shareable URL or QR code that anyone can use to request access. Best for onboarding multiple people or sharing at events. You set expiration (1-365 days) and usage limits. Requests require admin approval.',
                ],
            },
            {
                title: 'Role Permissions: Admin (Level 3)',
                content: 'Admins have full control over the location:',
                items: [
                    '✓ Manage all users: invite, remove, suspend, change roles',
                    '✓ Manage inventory: add, edit, delete items',
                    '✓ Adjust stock quantities',
                    '✓ Manage transfers: create, approve, reject transfers with trusted locations',
                    '✓ Manage trust relationships: create, approve, revoke connections with other locations',
                    '✓ Manage trust relationship settings: edit charge settings, emergency override, notes, balance adjustments',
                    '✓ Manage categories and storage locations',
                    '✓ Manage vendors and view private vendor data (contacts, notes)',
                    '✓ Manage shopping list: view, add, and delete items',
                    '✓ Manage purchase orders: create, edit, receive, and cancel orders',
                    '✓ View audit logs and member activity',
                    '✓ Configure location settings',
                    '✓ Checkout items and return all checkouts (not just their own)',
                ],
            },
            {
                title: 'Role Permissions: Inventory Manager (Level 2)',
                content: 'Inventory Managers can manage inventory, transfers, and related features:',
                items: [
                    '✓ Manage inventory: add, edit, delete items',
                    '✓ Adjust stock quantities',
                    '✓ Manage categories and storage locations',
                    '✓ Manage transfers: create, approve, reject transfers',
                    '✓ View trust relationships and their settings (read-only)',
                    '✓ Manage vendors and view private vendor data (contacts, notes)',
                    '✓ Manage shopping list: view, add, and delete items',
                    '✓ Manage purchase orders: create, edit, receive, and cancel orders',
                    '✓ Checkout items and return all checkouts (not just their own)',
                    '✓ Browse inventory of trusted locations (if granted permission)',
                    '✗ Cannot manage users, change roles, or invite members',
                    '✗ Cannot create, approve, or revoke trust relationships',
                    '✗ Cannot edit trust relationship settings or adjust balances',
                    '✗ Cannot view audit logs',
                ],
            },
            {
                title: 'Role Permissions: Member (Level 1)',
                content: 'Members have basic access with limited permissions:',
                items: [
                    '✓ View inventory items and their details',
                    '✓ Adjust stock quantities',
                    '✓ Checkout items',
                    '✓ Return their own checkouts only',
                    '✓ View shopping list and add items',
                    '✓ View purchase orders (read-only)',
                    '✗ Cannot add, edit, or delete items',
                    '✗ Cannot delete items from shopping list',
                    '✗ Cannot create purchase orders from shopping list',
                    '✗ Cannot create, edit, receive, or cancel purchase orders',
                    '✗ Cannot view or manage transfers',
                    '✗ Cannot view or manage trust relationships',
                    '✗ Cannot manage vendors, categories, or storage locations',
                    '✗ Cannot manage users or view audit logs',
                    '✗ Cannot return checkouts made by others',
                ],
            },
            {
                title: 'Managing Members',
                content: 'Keep your team organized and secure:',
                items: [
                    'Change Roles: Promote or demote members by changing their role (Admin only)',
                    'Suspend Members: Temporarily revoke access without removing them (Admin only)',
                    'Remove Members: Permanently remove a user from the location (Admin only)',
                    'View Audit Log: Track all member management actions and changes (Admin only)',
                    'Pending Joins: Review and approve/reject join requests from users who clicked join links',
                    'Join Links: Create, view, copy, or revoke shareable invitation links',
                ],
            },
            {
                title: 'Best Practices',
                content: 'Tips for effective member management:',
                items: [
                    'Start new members as "Member" role and promote them as they gain experience',
                    'Use "Add Member" for inviting specific individuals - the system automatically handles whether they need an invitation or can be added directly',
                    'Use join links with approval for open enrollment while maintaining control',
                    'Set appropriate expiration dates on join links (shorter for events, longer for ongoing use)',
                    'Regularly review the audit log to monitor member activity',
                    'Suspend rather than remove members if they may return later',
                    'Limit Admin role to trusted individuals who need full control',
                    'Assign Inventory Manager role to those who manage stock but don\'t need user management',
                ],
            },
        ],
        relatedLinks: [
            { label: 'Dashboard', routeName: 'dashboard', description: 'Return to dashboard' },
        ],
    },
};

/**
 * Fallback content for routes without specific help
 */
const fallbackContent: HelpContent = {
    title: 'Help',
    description: 'Welcome to the TIMS help system. This page provides context-specific guidance for using the application.',
    sections: [
        {
            title: 'Navigation',
            content: 'Use the navigation menu to access different areas:',
            items: [
                'Dashboard: Your central hub for all activities',
                'Locations: Manage inventory, vendors, and transfers',
                'Notifications: Stay updated on important events',
            ],
        },
        {
            title: 'Need More Help?',
            content: 'If you need assistance with a specific feature, navigate to that page and open the help panel again for context-specific guidance.',
        },
    ],
};
