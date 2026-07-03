---
name: report-generation
description: Generate PDF/DOCX/XLSX reports.
---
# Report Generation

## Endpoint: POST http://127.0.0.1:8081/generate_file.php
Body: {"type": "pdf|docx|xlsx", "title": "Report Title", "content": "markdown content", "data": []}

## Usage
Generate reports when Master asks for documentation of scans, findings, or summaries.
Format content as clean markdown. The endpoint converts to the requested format.
