# Three-Dimensional Design Standards

## Design intent

3D is a selective brand instrument used to communicate depth, transformation, hierarchy, or a meaningful product moment. It is not a default styling layer for every component.

## Approved use cases

- A distinctive hero or onboarding focal object.
- A milestone/result illustration that reinforces achievement.
- A carefully bounded interactive object where manipulation adds meaning.
- A premium plan/feature visual where it improves comprehension.

## Avoid

- 3D buttons, 3D tables, 3D charts, or 3D treatment on every card.
- Random floating cubes, spheres, robots, or abstract objects without semantic purpose.
- Strong neon, glowing outlines, excessive bloom, or noisy reflections.
- 3D that competes with content or reduces text contrast.
- Heavy real-time scenes on low-powered mobile devices.

## Depth system

Use a restrained three-level depth language:
- D1: slight surface lift, subtle shadow and border.
- D2: clear foreground/background separation, controlled perspective.
- D3: focal object only, with deliberate camera, lighting, and composition.

Depth should be consistent within one scene. Avoid mixing unrelated perspective directions.

## Material and lighting

Preferred materials:
- Matte or satin surfaces.
- Soft, broad key light.
- Restrained specular highlights.
- Realistic contact shadows.
- Brand purple as a controlled material accent; gold as a small premium detail.

Do not use mirror-like chrome or high-intensity emissive materials unless the brief explicitly requires them.

## Interaction

- Interactive 3D must have a clear purpose and accessible non-3D fallback.
- Provide keyboard and touch alternatives where practical.
- Avoid motion that causes disorientation.
- Pause or reduce motion when the user prefers reduced motion.
- Do not make essential information available only by rotating or manipulating an object.

## Performance budget

- Prefer pre-rendered assets for decorative 3D.
- Lazy-load below-the-fold scenes.
- Avoid blocking first contentful paint.
- Use compressed, appropriately sized assets and provide poster/fallback imagery.
- Avoid introducing a 3D engine for a single small decorative element.
- Respect device capability and reduced-motion settings.

## Review checklist

- Does 3D improve comprehension or brand recognition?
- Is the focal hierarchy still obvious?
- Does it work on mobile?
- Is there a static fallback?
- Does it respect performance and accessibility?
- Would the interface be clearer without it? If yes, remove it.
