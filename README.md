# RedGifs Video Block

A WordPress Gutenberg block that imports RedGifs videos by URL or video ID and converts them into native video blocks stored in your media library.

## Features

- Import any RedGifs video by pasting its URL or bare video ID
- Supports both `/watch/` and `/ifr/` URL formats
- Sideloads both the HD video and poster image into your Media Library
- Replaces itself with a native `core/video` block after import
- Caches RedGifs API auth tokens as transients to avoid repeat requests
- Automatically retries on expired tokens with a fresh authentication
- Checks for duplication so the same video is never downloaded twice
- Validates file MIME types before importing to prevent unexpected uploads
- Communicates via the WordPress REST API with automatic nonce handling
- Supports importing via the Enter key or URL
- Enforces the`upload_files` capability so only authorised users can import
- Logs all API and sideload errors server-side for easy debugging

