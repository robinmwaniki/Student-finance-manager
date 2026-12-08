# Homepage video assets

The public homepage supports two original, self-hosted video experiences. The Blade view keeps static fallbacks when optional media files are not present.

## Asset paths

Place approved media in `public/videos/`:

| File | Purpose | Recommended format |
|---|---|---|
| `hero-background.webm` | Muted decorative hero loop | WebM/VP9 or AV1, 6–12 seconds |
| `hero-background.mp4` | Hero compatibility fallback | MP4/H.264, 6–12 seconds |
| `product-demo.webm` | User-initiated walkthrough | WebM/VP9 or AV1, 60–120 seconds |
| `product-demo.mp4` | Walkthrough compatibility fallback | MP4/H.264, 60–120 seconds |
| `product-demo-poster.svg` | Walkthrough poster | SVG, 16:9 |
| `product-demo-en.vtt` | English captions | WebVTT |

The hero video loads only when a media file exists, the user has not requested reduced motion, and the browser does not signal data-saving or a slow 2G connection. It is muted, inline, started when visible, and paused when the page is hidden. `/bg.jpg` remains the hero poster and static fallback.

The product walkthrough never autoplays. Native video controls provide keyboard-accessible playback. Captions are loaded when the VTT file exists, and the visible transcript remains available even before video assets are supplied.

## Production requirements

- Record original footage of the current application using synthetic demo data only. Never expose actual user accounts, names, transactions, credentials, or private information.
- Cover income, expenses, budgets, savings, reports, and notifications. Verify each workflow against the current application before recording.
- Use only footage, music, fonts, and other assets owned by the project or licensed for redistribution. The hero must contain no audio.
- Export WebM and MP4 where practical. Use 16:9 for the walkthrough and a crop-safe composition for the hero. Keep the hero loop short and low-detail.
- Compress responsibly, remove metadata, and avoid oversized 4K files. Initial page rendering must not wait for video downloads.
- Create accurate English captions in WebVTT and keep the transcript synchronized with the final recording.
- Keep static fallbacks available; homepage navigation and registration must never depend on video playback.

## Validation

Verify desktop and mobile layouts, reduced-motion behavior, data-saver behavior, autoplay rejection, keyboard controls, captions, and the static fallback when one or more files are absent. Run the homepage feature test and the full Laravel CI suite.