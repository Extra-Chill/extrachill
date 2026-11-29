# Button Styling Integration

The button styling system maps data-machine-events modal and ticket buttons to ExtraChill theme's button class structure.

## How It Works

The plugin filters data-machine-events button classes to add theme-compatible classes without modifying the plugin's templates.

### Integration Points
1. **Modal Buttons**: Primary and secondary buttons in event modals
2. **Ticket Buttons**: Ticket purchase call-to-action buttons

## Modal Button Styling

### data_machine_events_modal_button_classes Filter

Adds theme button classes to modal buttons based on button type.

**Filter Parameters:**
- `$classes` (array): Default button classes from data-machine-events
- `$button_type` (string): Button type ('primary' or 'secondary')

**Button Type Mapping:**

#### Primary Buttons
```php
case 'primary':
    $classes[] = 'button-primary';       // Theme's primary blue accent button
    $classes[] = 'button-large';   // Large button size
    break;
```

**Result:**
```html
<button class="button button-primary button-large">
    Confirm
</button>
```

#### Secondary Buttons
```php
case 'secondary':
    $classes[] = 'button-tertiary';       // Theme's neutral button
    $classes[] = 'button-medium';  // Medium button size
    break;
```

**Result:**
```html
<button class="button button-tertiary button-medium">
    Cancel
</button>
```

### Filter Implementation
```php
public function add_modal_button_classes($classes, $button_type) {
    switch ($button_type) {
        case 'primary':
            $classes[] = 'button-primary';
            $classes[] = 'button-large';
            break;
        case 'secondary':
            $classes[] = 'button-tertiary';
            $classes[] = 'button-medium';
            break;
    }
    return $classes;
}
add_filter('data_machine_events_modal_button_classes', array($this, 'add_modal_button_classes'), 10, 2);
```

## Ticket Button Styling

### data_machine_events_ticket_button_classes Filter

Adds theme button classes to ticket purchase buttons for prominent call-to-action appearance.

**Filter Parameters:**
- `$classes` (array): Default button classes from data-machine-events

**Class Mapping:**
```php
$classes[] = 'button-primary';       // Theme's primary blue accent button
$classes[] = 'button-large';   // Large button size
```

**Result:**
```html
<a href="[ticket-url]" class="datamachine-ticket-button button-primary button-large">
    Buy Tickets
</a>
```

### Filter Implementation
```php
public function add_ticket_button_classes($classes) {
    $classes[] = 'button-primary';
    $classes[] = 'button-large';
    return $classes;
}
add_filter('data_machine_events_ticket_button_classes', array($this, 'add_ticket_button_classes'), 10, 1);
```

## Add to Calendar Toggle Styling

### data_machine_events_add_to_calendar_button_classes Filter

Styles the single-event "Add to Calendar" toggle as a tertiary action so it
doesn't compete with buying tickets or responding to an RSVP.

**Filter Parameters:**
- `$classes` (array): Default style classes from data-machine-events (`['ticket-button']`)

**Class Mapping:**
```php
$classes[] = 'button-tertiary';
$classes[] = 'button-medium';
```

### Filter Implementation
```php
public function add_calendar_toggle_button_classes($classes) {
    $classes[] = 'button-tertiary';
    $classes[] = 'button-medium';
    return $classes;
}
add_filter('data_machine_events_add_to_calendar_button_classes', array($this, 'add_calendar_toggle_button_classes'), 10, 1);
```

The toggle's own base classes (`dm-events-action-btn dm-events-add-to-calendar-toggle`)
are always present and handle layout (icon alignment, dropdown positioning); the
filter only augments the style classes.

## Theme Button Classes

### button-primary (Primary)
Theme's primary blue accent button for important actions:
- Ticket purchase buttons
- Modal confirmation buttons
- Call-to-action buttons

**Visual Characteristics:**
- Cyan background with dark text in light mode; blue background with white text in dark mode
- Hover stays in the same color family and keeps at least 4.5:1 text contrast
- Keyboard focus styling
- High visual prominence

### button-secondary (Supporting)
Use for supporting actions such as Share or opening the checkout form.

### button-tertiary (Neutral)
Use for low-emphasis actions such as Add to Calendar, More Info, and Cancel:
- Modal cancel buttons
- Dismissal actions
- Lower-priority interactions

**Visual Characteristics:**
- Neutral background color
- Subtle styling
- Hover and focus states
- Lower visual prominence than button-primary

### button-large
Large button size for prominent display:
- Maximum button padding
- Larger font size
- Used for primary actions

### button-medium
Medium button size for secondary actions:
- Standard button padding
- Standard font size
- Used for secondary actions

## Button Size Pairing

### Primary Actions (button-primary + button-large)
- Ticket purchase buttons
- Modal confirmation buttons
- Maximum visual prominence

### Secondary Actions (button-tertiary + button-medium)
- Modal cancel buttons
- Dismissal actions
- Reduced visual prominence

## Dual Compatibility

The plugin maintains both data-machine-events classes AND theme classes:

**Modal Primary Button:**
```html
<button class="button button-primary button-large">
```

**Ticket Button:**
```html
<a class="datamachine-ticket-button button-primary button-large">
```

This ensures:
- data-machine-events default styles apply
- Theme custom styles enhance appearance
- No conflicts between plugin and theme CSS

## Theme Requirements

The ExtraChill theme must include button styling for:

### Button Classes
```css
.button-primary {
    /* Primary button styling */
}

.button-tertiary {
    /* Neutral button styling */
}

.button-large {
    /* Large button size */
}

.button-medium {
    /* Medium button size */
}
```

### Combined Classes
```css
.button-primary.button-large {
    /* Primary large button styling */
}

.button-tertiary.button-medium {
    /* Neutral medium button styling */
}
```

## Example Output

### Ticket Purchase Button
```html
<a href="https://tickets.example.com/event/123" 
   class="datamachine-ticket-button button-primary button-large"
   target="_blank" 
   rel="noopener noreferrer">
    Buy Tickets
</a>
```

### Modal Confirmation Button
```html
<button type="submit" 
        class="button button-primary button-large">
    Confirm Reservation
</button>
```

### Modal Cancel Button
```html
<button type="button" 
        class="button button-tertiary button-medium"
        data-dismiss="modal">
    Cancel
</button>
```
