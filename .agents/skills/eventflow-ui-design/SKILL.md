---
name: eventflow-ui-design
description: >-
  Apply the EventFlow visual design system, responsive grid layouts, accessible
  UI states, and Angular 22 component patterns when building or styling pages in
  front/. Use when designing layouts, cards, badges, forms, banners, or loading states.
---

# EventFlow UI & Layout Design System

Use this design system to keep `front/` visually cohesive, modern, responsive, and accessible (matching `@angular-eslint/template-accessibility`).

## 1. Visual Tokens (`front/src/styles.css`)

Define and reuse CSS custom properties in `:root`:
- **Surfaces**: `#f8fafc` (`--bg-canvas`), `#ffffff` (`--bg-surface`), `#f1f5f9` (`--bg-subtle`), `1px solid #e2e8f0` (`--border-subtle`).
- **Brand & Accent**: `#4f46e5` (`--accent`), `#4338ca` (`--accent-hover`), `#7c3aed` (`--accent-secondary`) for primary CTAs and brand highlights.
- **Semantic States**:
  - Success / Confirmed: `#047857` text on `#ecfdf5` with `#a7f3d0` border.
  - Warning / Pending: `#b45309` text on `#fffbeb` with `#fde68a` border.
  - Danger / Full / Error: `#be123c` text on `#fff1f2` with `#fecdd3` border.
  - Info / Free: `#0369a1` text on `#f0f9ff` with `#bae6fd` border.
- **Typography & Numerals**: Use `Plus Jakarta Sans` / `Inter` / `system-ui` fallback, tight display letter-spacing (`-0.025em`), and `font-variant-numeric: tabular-nums` on prices, dates, and remaining-seat counts.

## 2. Layout & Responsive Grid Rules

- **Sticky Frosted Topbar**: `backdrop-filter: blur(12px)`, max-width `72rem` inner container, brand logo on left, user pill + `Déconnexion` button only when `auth.isAuthenticated()` (keep topbar button-free for anonymous visitors to satisfy `app.spec.ts`).
- **Page Shell**: Centered container (`max-width: 72rem`, generous padding `2rem 1.25rem 4rem`), clear hero header (`h1` + short subtitle) paired with compact KPI summary pills when listing resources.
- **Card Grid (`.cards`)**: `display: grid; grid-template-columns: repeat(auto-fill, minmax(20rem, 1fr)); gap: 1.25rem;` with uniform card height (`display: flex; flex-direction: column`) and footer actions pinned to the bottom (`margin-top: auto`).
- **Capacity Meter**: Every event card pairs text (`X place(s) restante(s) sur Y`) with a smooth visual progress bar shifting color by occupancy (`< 25%` left -> amber, `0` -> rose).

## 3. Interactive States & Accessibility

- **Inline & Fatal Errors**: Keep `loadError` (replaces empty canvas) separate from `actionError` (`role="alert"` banner above `.cards`) and payment/status notices (`role="status"`).
- **Loading & Disabled States**: Show animated shimmer `.skeleton-card` placeholders while `events() === null`, and `[disabled]` pending state on clicked action buttons to prevent double submissions.
- **SVG & A11y**: Decorative icons inside buttons/metadata must have `aria-hidden="true"`. Always associate `<label for="...">` with form inputs and preserve semantic classes tested by Vitest (`.brand`, `.cards`, `.card`, `.register`, `.cancel`, `.badge.inscribed`, `.badge.pending`, `.badge.full`).
