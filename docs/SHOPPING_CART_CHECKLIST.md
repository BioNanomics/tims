# Shopping Cart Feature - Implementation Checklist

Use this checklist to track progress during implementation.

---

## Phase 1: Cart State Management ⬜

### TrustedInventory/Index.vue - Script Section
- [ ] Add CartItem interface definition
- [ ] Add cart ref (array of CartItem)
- [ ] Add showCartModal ref (boolean)
- [ ] Add showToast, toastMessage, toastType refs
- [ ] Add cartStorageKey computed property
- [ ] Implement loadCartFromStorage()
- [ ] Implement saveCartToStorage()
- [ ] Implement addToCart(itemId, quantity)
- [ ] Implement removeFromCart(itemId)
- [ ] Implement updateCartItemQuantity(itemId, quantity)
- [ ] Implement clearCart()
- [ ] Implement cartItemCount computed property
- [ ] Implement getCartItemForItem(itemId)
- [ ] Implement navigateToTransferWithCart()
- [ ] Call loadCartFromStorage() in onMounted()
- [ ] Test localStorage read/write

---

## Phase 2: Toast Notification Component ⬜

### Create Toast.vue Component
- [ ] Create file: resources/js/Components/Toast.vue
- [ ] Add props: show, message, type
- [ ] Add emit: close
- [ ] Add auto-dismiss after 3 seconds
- [ ] Add transition animations
- [ ] Add success icon (green checkmark)
- [ ] Add error icon (red X)
- [ ] Add info icon (blue i)
- [ ] Add close button
- [ ] Test toast display and auto-dismiss

### Integrate Toast in TrustedInventory/Index.vue
- [ ] Import Toast component
- [ ] Add Toast component to template
- [ ] Bind show, message, type props
- [ ] Handle @close event
- [ ] Test toast on add to cart
- [ ] Test toast on remove from cart

---

## Phase 3: Cart UI - Header & Icon ⬜

### TrustedInventory/Index.vue - Template
- [ ] Add cart icon button in header (desktop)
- [ ] Add cart count badge to icon
- [ ] Ensure 44x44px minimum touch target
- [ ] Add click handler to open modal
- [ ] Add conditional rendering (canInitiateTransfer)
- [ ] Test cart icon visibility
- [ ] Test badge count updates

---

## Phase 4: Cart UI - Add to Cart Buttons ⬜

### Desktop Table View
- [ ] Add "Add to Cart" column header
- [ ] Add "+" button in each item row
- [ ] Ensure 44x44px minimum touch target
- [ ] Add click handler to addToCart()
- [ ] Disable button if available_quantity === 0
- [ ] Add hover states
- [ ] Test button functionality

### Mobile Card View
- [ ] Add "+" button in item card action area
- [ ] Ensure 44x44px minimum touch target
- [ ] Add click handler to addToCart()
- [ ] Disable button if available_quantity === 0
- [ ] Add hover/active states
- [ ] Test button functionality

---

## Phase 5: Cart UI - Cart Modal ⬜

### Modal Structure
- [ ] Add Modal component with showCartModal binding
- [ ] Add modal header: "Shopping Cart"
- [ ] Add empty state (cart icon + message)
- [ ] Add cart items list container
- [ ] Add scrollable area (max-h-96)
- [ ] Test modal open/close

### Cart Item Rows
- [ ] Display item name
- [ ] Display item SKU
- [ ] Add quantity input (44px min height)
- [ ] Add remove button (44x44px min)
- [ ] Bind quantity to cart item
- [ ] Handle quantity change event
- [ ] Handle remove button click
- [ ] Test quantity updates
- [ ] Test item removal

### Cart Actions
- [ ] Add "Clear Cart" button (SecondaryButton)
- [ ] Add "Initiate Transfer" button (PrimaryButton)
- [ ] Show item count in transfer button text
- [ ] Handle clear cart click
- [ ] Handle initiate transfer click
- [ ] Test both actions

---

## Phase 6: Mobile FAB (Floating Action Button) ⬜

### Mobile-Only Cart Button
- [ ] Add FAB button (fixed bottom-right)
- [ ] Set size to 56x56px (14x14 Tailwind)
- [ ] Add cart icon
- [ ] Add cart count badge
- [ ] Add click handler to open modal
- [ ] Add md:hidden class (mobile only)
- [ ] Ensure doesn't overlap content
- [ ] Test on mobile devices
- [ ] Test on different screen sizes

---

## Phase 7: Transfer Create Integration ⬜

### Transfers/Create.vue - Props
- [ ] Add preselectedCartItems prop (string | null)

### Transfers/Create.vue - Script
- [ ] Implement parseCartItems() function
- [ ] Add watch on availableItems to parse cart
- [ ] Validate parsed items against available stock
- [ ] Adjust quantities if exceeding available
- [ ] Filter out unavailable items
- [ ] Test cart parsing with valid data
- [ ] Test cart parsing with invalid data

### Transfers/Create.vue - Clear Cart
- [ ] Add localStorage.removeItem() in onSuccess
- [ ] Use preselectedOtherLocationId for cart key
- [ ] Test cart clearing after successful transfer
- [ ] Test cart NOT cleared on error

---

## Phase 8: Backend Controller Update ⬜

### TransferController.php
- [ ] Add cart_items to query parameters in create()
- [ ] Pass cart_items to Inertia render
- [ ] Test query parameter passing
- [ ] Verify Inertia props received in Vue

---

## Phase 9: Mobile Accessibility Audit ⬜

### Touch Target Verification
- [ ] Cart icon: 44x44px minimum ✓
- [ ] Add to cart buttons (desktop): 44x44px ✓
- [ ] Add to cart buttons (mobile): 44x44px ✓
- [ ] FAB: 56x56px ✓
- [ ] Quantity inputs: 44px height ✓
- [ ] Remove buttons: 44x44px ✓
- [ ] Clear cart button: 44px height ✓
- [ ] Initiate transfer button: 44px height ✓

### Responsive Behavior
- [ ] Test on iPhone (Safari)
- [ ] Test on Android (Chrome)
- [ ] Test on tablet (iPad)
- [ ] Test landscape orientation
- [ ] Test portrait orientation
- [ ] Verify no horizontal scrolling

---

## Phase 10: Functional Testing ⬜

### Cart Operations
- [ ] Add item to empty cart
- [ ] Add same item twice (quantity increases)
- [ ] Add different items
- [ ] Update item quantity
- [ ] Remove item from cart
- [ ] Clear entire cart
- [ ] Cart persists after page refresh
- [ ] Cart persists after filter changes
- [ ] Cart isolated per trusted location

### Transfer Flow
- [ ] Navigate to transfer with cart
- [ ] Cart items pre-populate correctly
- [ ] Quantities respect available stock
- [ ] Submit transfer successfully
- [ ] Cart cleared after success
- [ ] Cart NOT cleared on error

### Edge Cases
- [ ] Add item with 0 available quantity (disabled)
- [ ] Add item exceeding available quantity
- [ ] Cart with items no longer available
- [ ] localStorage quota exceeded
- [ ] Malformed cart data in localStorage
- [ ] Empty cart navigation
- [ ] Multiple browser tabs (same location)

---

## Phase 11: Browser Compatibility Testing ⬜

### Desktop Browsers
- [ ] Chrome (latest)
- [ ] Firefox (latest)
- [ ] Safari (latest)
- [ ] Edge (latest)

### Mobile Browsers
- [ ] Safari iOS (latest)
- [ ] Chrome Android (latest)
- [ ] Samsung Internet (latest)

---

## Phase 12: Performance Testing ⬜

### Performance Checks
- [ ] Cart with 1 item
- [ ] Cart with 10 items
- [ ] Cart with 50 items
- [ ] Page load time (with cart)
- [ ] Page load time (without cart)
- [ ] localStorage read/write speed
- [ ] Modal open/close animation smooth

---

## Phase 13: User Acceptance Testing ⬜

### User Scenarios
- [ ] User adds multiple items to cart
- [ ] User reviews cart before transfer
- [ ] User adjusts quantities in cart
- [ ] User removes unwanted items
- [ ] User initiates transfer from cart
- [ ] User completes transfer successfully
- [ ] User sees cart cleared after transfer

---

## Phase 14: Documentation ⬜

### Code Documentation
- [ ] Add JSDoc comments to cart functions
- [ ] Add inline comments for complex logic
- [ ] Update component prop types

### User Documentation
- [ ] (Optional) Create user guide
- [ ] (Optional) Add help tooltips

---

## Phase 15: Final Review ⬜

### Code Quality
- [ ] No console errors
- [ ] No console warnings
- [ ] No TypeScript errors
- [ ] No linting errors
- [ ] Code follows project conventions

### Feature Completeness
- [ ] All requirements met
- [ ] All edge cases handled
- [ ] All tests passing
- [ ] Mobile accessibility verified
- [ ] Browser compatibility verified

---

## Deployment Checklist ⬜

- [ ] Create feature branch
- [ ] Commit changes with descriptive messages
- [ ] Push to remote repository
- [ ] Create pull request
- [ ] Request code review
- [ ] Address review feedback
- [ ] Merge to main branch
- [ ] Deploy to staging environment
- [ ] Test on staging
- [ ] Deploy to production
- [ ] Monitor for errors
- [ ] Announce feature to users

---

## Post-Deployment ⬜

- [ ] Monitor error logs
- [ ] Monitor user feedback
- [ ] Track cart usage metrics
- [ ] Identify improvement opportunities
- [ ] Plan future enhancements
