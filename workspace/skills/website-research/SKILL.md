# Website Research Skill

## Overview
**Skill**: Website Research & Analysis  
**Purpose**: Comprehensive reconnaissance and analysis of websites to understand their purpose, features, and tool offerings  
**Status**: ✅ Active and tested (example.com successfully analyzed)

## Quick Reference

### Primary Methods
1. **Direct Fetch** - Use `web_fetch` for simple HTML extraction
2. **CURL + grep** - Use for structured data extraction (tool lists, links)
3. **Browser Control** - Use for interactive sites requiring JavaScript

### Command Patterns
```bash
# Extract all links from a website
curl -s "https://example.com" | grep -oP 'href="[^"]+"' | sort -u

# Extract specific patterns (tools, pages, etc.)
curl -s "https://example.com" | grep -i "tool\|href" | head -50

# Full page content for analysis
curl -s "https://example.com" | grep -oP '(?<=<title>)[^<]+'
```

## Case Study: FastToolsHQ.com Analysis

### Site Summary
- **Name**: FastToolsHQ
- **Tagline**: "Free Online Tools"
- **Mission**: Make everyday digital tasks simple and fast
- **Philosophy**: No bloated software, no endless signups, instant accessibility

### Key Features Discovered
1. **100+ Free Tools** across multiple categories
2. **No login required** - instant access
3. **Multi-language support** (8 languages: EN, FR, ES, DE, RU, AR, HI, ZH)
4. **Lightweight & fast** - anti-bloat design philosophy
5. **Popular Games** included (2048, Solitaire, Sudoku, Minesweeper)

### Tool Categories Catalogued

#### 📄 PDF Utilities
- PDF Compressor, Converter, Editor, Protect
- Excel/Word/PowerPoint to PDF
- Image to PDF

#### 🖼️ Image Tools
- Background Remover, Compressor, Converter
- Cropper, Editor, Resizer
- HEIC Converter, PSD Viewer
- Image Steganography

#### 🔐 Security & Privacy
- Password Generator, Hash Generator
- File Encryptor, Text Encrypt
- Email Validator, Analyzer, Auth Generator
- Temp Email, Temp SMS
- Secure Share

#### 🌐 Network & Web
- IP Lookup, DNS Lookup, Ping Test
- Port Checker, Traceroute
- Website Info, User Agent
- UUID Generator, MAC Generator
- URL Encoder/Shortener

#### 💰 Finance Calculators
- Budget Planner, Loan Calculator
- Compound Interest, Dividend Calculator
- Currency Converter, Crypto Prices
- Tax Calculator, Tip Calculator
- Discount Calculator, Pay Raise Calculator

#### 🧮 General Utilities
- Calculator, Unit Converter
- Age Calculator, BMI Calculator
- GPA Calculator, Percentage Calculator
- Sunrise/Sunset, Weather, Air Quality
- UV Index, Heat Index, Wind Chill
- Speed Test, World Clock

#### 🎮 Games (Bonus)
- 2048, Solitaire, Sudoku
- Minesweeper, Memory Match, Checkers

#### 📝 Text & Code Tools
- JSON Formatter/Minifier, CSV to JSON
- Base64, Case Converter
- Lorem Ipsum, Word Counter
- Text Compare, Grammar Checker
- Code Minifier, Morse Code
- Whitespace Cleaner, Remove Line Breaks

#### 📊 Productivity
- QR Generator/Reader, Barcode Generator/Reader
- Resume Builder, Chat Room
- Document Scanner, Excel Viewer

<!-- Full reference in skill_references_archive -->
