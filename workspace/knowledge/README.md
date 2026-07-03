# Kali's Knowledge Base

**Location:** `~/.openclaw/workspace/knowledge/`  
**Purpose:** Persistent storage for techniques, findings, and reference guides

---

## 📂 Available Guides

| File | Topic | Date | Description |
|------|-------|------|-------------|
| `samsung_tv_traffic_analysis_20260301.md` | Network Analysis | 2026-03-01 | Deep packet inspection of Samsung Smart TV YouTube streaming |
| `arp_spoofing_technique_guide.md` | Network Security | 2026-03-01 | Complete guide to ARP spoofing for traffic interception |

---

## 🏷️ Categories

### Network Security
- ARP Spoofing
- Traffic Analysis
- Smart TV/IoT Security
- WiFi Pentesting (see skill)

### Forensics & Analysis
- Packet Capture (tshark/tcpdump)
- Protocol Analysis
- Encrypted Traffic Metadata Extraction

---

## 📝 How to Use

**To recall a technique:**
```bash
cat ~/.openclaw/workspace/knowledge/<filename>
```

**To search for a technique:**
```bash
grep -r "keyword" ~/.openclaw/workspace/knowledge/
```

**To add new knowledge:**
1. Create new .md file with descriptive name
2. Follow format: `topic_description_YYYYMMDD.md`
3. Update this README

---

## 🔄 Last Updated

- **2026-03-01**: Added Samsung TV analysis + ARP spoofing guide

---

*Master can ask me to recall any of these techniques at any time.*