# AI / "Vibe-Coded" Design Tells: Research and Rules for Side House

Compiled December 7, 2026 from web articles, audits and community threads (sources at the bottom). Goal: stop the Side House site from reading as "AI-made", and give coding agents (Copilot, Codex, Claude) rules they can follow. Read this together with `DESIGN.md` and `AGENTS.md`.

## 1. Why so many sites look alike

- Models output the statistical average of what they were trained on. Left unconstrained, they pick the most common color, radius, shadow and font every time.
- Tailwind's default indigo button flooded the training data. Its co-founder publicly joked about it. The cause is plausible, not proven.
- One designer calls the result "design with no author": clean, competent, and not coming from anywhere.
- Anthropic ships a design skill whose main job is banning its own model's defaults. The fix is a constraints file, not a better prompt.
- An audit of 1,590 Show HN launches (April 2026) found 22% triggered 4+ of 16 tells, 32% triggered 2 to 3, and 46% triggered 0 to 1. One tell proves nothing. The aggregate gives it away.

## 2. Tell catalog

### Shape and components
| Tell | Notes / alternative |
|---|---|
| Pill-shaped buttons, often with an arrow ("Get started →") | See section 3. Use a small radius, text-only labels. |
| One large radius (16 to 24px) on every card, button, input and modal | Use a small radius scale with meaning: small for inline controls, slightly larger for containers. |
| Glassmorphism: translucent surface, backdrop blur, 10% white border | Only works over something interesting. Use solid surfaces. |
| Colored left or top border on cards and callouts | Called almost as reliable a sign as em-dashes in text. Use a tint plus a text label. |
| Gradient borders or outlines "to imply premium" | Remove. A plain 1px border is enough. |
| Shadow + border + background tint on the same card | Pick one. |
| Identical feature cards, each with an icon (or emoji) on top | Vary the layout. Lead with the primary feature. |
| Small uppercase badge above the hero heading | Remove or replace with real content. |
| Same hover effect (lift, fade, scale) on everything | Tune hover to the element. Do not lift things that are not clickable. |

### Color
| Tell | Notes / alternative |
|---|---|
| Purple, violet or indigo accents; purple-to-blue gradient | Use one brand color chosen from the real brand. |
| Gradient text in headlines | Called the number one tell in one source. Use solid text and weight. |
| Dark void background with glowing orbs, large colored glows, colored box-shadows | Use a flat background and put real content in the hero. |
| Permanent dark mode with mid-grey body text and barely passing contrast | Keep contrast at 4.5:1 or better. Offer a real light mode. |
| The default emerald success green (#10B981) | Tune status colors to the brand hue. |
| Brand color on every surface (nav, links, borders, badges, focus) | Reserve it for the logo and the primary action. |

### Typography
| Tell | Notes / alternative |
|---|---|
| Inter everywhere, especially centered hero headlines | Make a deliberate font choice. Changing the font is the highest-leverage fix. |
| Favorite combos: Space Grotesk, Instrument Serif, Geist | Avoid stacking them by default. |
| One italic serif word inside a sans headline | One family per heading. |
| All-caps section labels and badges | Use sparingly. |
| Semibold body text, loose big headlines, default 12/14/16/18/24/30/36/48 scale | Body 400, tight tracking on large headings, a real modular scale. |

### Layout
| Tell | Notes / alternative |
|---|---|
| Centered hero, three equal cards, CTA band, footer | Vary section shapes. Use left alignment for narrative. |
| Stat banner rows, numbered 1-2-3 steps, every section the same height | Use only if real. Give some sections more weight. |
| Everything visible at once | Use progressive disclosure: show what the user needs at each step. |

### Content
| Tell | Notes / alternative |
|---|---|
| Generic headlines and filler verbs (streamline, unlock, supercharge) | Write what the product actually does. |
| "Not just X, it's Y" sentences, emoji in headings | Rewrite in a real person's voice. |
| Round invented stats, fake logos, fake testimonials, status dots wired to nothing | Remove anything you cannot source. This one costs trust. |
| Placeholder names and brands (John Doe, Acme) | Use real or locally fitting content. |

### States and motion
| Tell | Notes / alternative |
|---|---|
| Only the happy path exists | Design the empty, loading, error and disabled states. |
| Decorative motion with no information value | Motion should answer a question (did my click register?). |
| `outline: none` with no focus-visible replacement | Always keep a visible focus ring. |

## 3. Pill buttons specifically

- One field guide lists round CTA pills with chevron arrows as a component tell, next to rounded-everything cards and gradient buttons.
- One ban list written for coding agents includes "no pill buttons", together with a single small radius everywhere.
- Hero eyebrow pills above the main heading appear in the Show HN audit's pattern list.
- Honest caveat: no source says a pill alone proves AI. It counts as part of a pattern. Removing it still helps, and it costs nothing.
- Direction for Side House: buttons use a 6px radius, text-only labels, no trailing arrows.

## 4. Do not overcorrect

- The tells move. One thread says the current generation of slop is beige backgrounds, small gray type and serif fonts. Avoiding the old list can land you on the new one.
- Readability beats originality. Generated pages usually have fine contrast and font sizes, and plenty of hand-built sites are worse.
- Gradients and rounded corners are fine on their own. They become a tell when nobody chose them.
- What protects a site: real content, decisions you can explain, and a written constraints file that agents must follow.

## 5. Audit of the current Side House design (DESIGN.md)

| Current rule | Tell? | Decision |
|---|---|---|
| Buttons always pill-shaped (`--r-pill`) | Yes | 6px radius |
| Radii 10 / 14 / 20px on everything | Yes (large uniform radius) | 4 / 6 / 8px |
| Cards with green-to-blue gradient outline | Yes (gradient border) | 1px solid `--border`, solid surface |
| `--brand-grad` accents on headings, badges, outlines | Yes | Remove. Solid colors only. |
| Green corner glows on the page background | Yes (glows) | Flat `--bg` |
| Glass overlay card with `blur(8px)` | Yes (glassmorphism) | Solid `--surface` |
| Toast with a colored left bar | Yes (colored left border) | Status icon + bold label, no bar |
| Hover lift of 2px on buttons and cards | Yes (same hover everywhere) | Buttons change color only. Cards lift only if clickable. |
| Pill badges | Partly | 4px radius with a text label |
| One brand word colored in every heading | Close to the accent-word tell | Review in pass 2 |
| Montserrat | No (not the Inter default) | Keep |
| Brand green `#009D57` | No (not purple or indigo) | Keep |
| Dark default with a real light mode | Acceptable | Keep contrast at 4.5:1 or better |
| Three-column court cards, stat cards, stepper | Watch | Check for identical icon-topped cards in pass 2 |

## 6. Rules for Side House (paste-ready for agents)

```
Anti-slop rules (docs/design-tells.md):
- No pill buttons, no pill badges. Radius scale: 4px small, 6px controls, 8px containers.
  Fully round shapes only for avatars, status dots and toggle switches.
- Buttons: text labels only. No trailing arrows or chevrons.
- No gradients anywhere (text, backgrounds, borders, buttons).
- No glows, colored box-shadows, blurred blobs or backdrop-filter.
- No colored left or top borders on cards, toasts or callouts. Use an icon and a text label.
- Cards: one separator only (1px border OR a background step, not both with a shadow).
- Hover: buttons change color/background only. Non-clickable elements never move.
- No emoji as icons or in headings. One icon set only, no icon circles on cards.
- Do not invent stats, testimonials, logos or status indicators. Leave a TODO.
- Every screen needs empty, loading, error and disabled states.
- Keep a visible :focus-visible ring and prefers-reduced-motion handling.
- Use only colors defined in tokens.css.
```

## 7. Plan

1. Pass 1 (CSS and DESIGN.md only): radius scale, buttons, cards, background glows, glass, toasts, gradients, hover lifts.
2. Pass 2: heading accent words, hero or section badges, icon-topped feature cards, copy and stats.
3. Pass 3: empty, loading and error states on every page.

After each pass, run the reverse squint test: show a screenshot to a fresh AI chat and ask which tool built it. If it guesses, so can visitors.

## Sources

- DEV Community, "How to Make Your Website Not Look AI-Generated: 9 Tells From Slopstrap's CSS": https://dev.to/alanwest/how-to-make-your-website-not-look-ai-generated-9-tells-from-slopstraps-css-3a73
- Adrian Krebs, "Scoring Show HN submissions for AI design patterns" (April 2026): https://adriankrebs.ch/blog/design-slop/
- Kosta Canatselis, "Spot the Slop: A UI Designer's Guide to Fixing AI Defaults": https://world.hey.com/kostac/spot-the-slop-a-ui-designer-s-guide-to-fixing-ai-defaults-4c448c9c
- Robots on Payroll, "how to avoid that 'vibe coded' look": https://robotsonpayroll.substack.com/p/how-to-avoid-that-vibe-coded-look
- Laith Aljunaidy, "How to detect AI slop in your design" (ux-skill wiki): https://github.com/Laith0003/ux-skill/wiki/How-to-detect-AI-slop-in-your-design
- MindStudio, "How to Make Your AI-Generated Website Not Look Vibecoded": https://www.mindstudio.ai/blog/avoid-vibecoded-landing-pages
