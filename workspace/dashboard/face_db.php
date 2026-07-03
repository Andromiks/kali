<?php
/**
 * Face ID Database Manager
 * View, rename, delete registered face encodings
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '🔍 Face ID Database';

// === API Handlers ===
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? '';
    $dbPath = '/home/kali/.openclaw/workspace/memory_system/kali_memory.db';

    if (!file_exists($dbPath)) {
        echo json_encode(['success' => false, 'error' => 'Face DB not found']);
        exit;
    }

    $db = new SQLite3($dbPath);

    if ($action === 'list_faces') {
        $results = [];
        $q = $db->query("SELECT id, name, contact_id, source_image, created_at FROM kali_face_encodings ORDER BY name, created_at");
        while ($row = $q->fetchArray(SQLITE3_ASSOC)) {
            $results[] = $row;
        }
        // Group by name
        $grouped = [];
        foreach ($results as $r) {
            $name = $r['name'];
            if (!isset($grouped[$name])) {
                $grouped[$name] = ['name' => $name, 'encodings' => [], 'contact_id' => $r['contact_id']];
            }
            $grouped[$name]['encodings'][] = [
                'id' => $r['id'],
                'source_image' => $r['source_image'],
                'created_at' => $r['created_at'],
            ];
        }
        echo json_encode(['success' => true, 'faces' => array_values($grouped), 'total' => count($results)]);
        $db->close();
        exit;
    }

    if ($action === 'rename_face') {
        $oldName = $input['old_name'] ?? '';
        $newName = trim($input['new_name'] ?? '');
        if (empty($oldName) || empty($newName)) {
            echo json_encode(['success' => false, 'error' => 'Names required']);
            $db->close(); exit;
        }
        $stmt = $db->prepare("UPDATE kali_face_encodings SET name = :new WHERE name = :old");
        $stmt->bindValue(':new', $newName, SQLITE3_TEXT);
        $stmt->bindValue(':old', $oldName, SQLITE3_TEXT);
        $stmt->execute();
        $affected = $db->changes();
        echo json_encode(['success' => true, 'renamed' => $affected]);
        $db->close(); exit;
    }

    if ($action === 'delete_face') {
        $name = $input['name'] ?? '';
        if (empty($name)) {
            echo json_encode(['success' => false, 'error' => 'Name required']);
            $db->close(); exit;
        }
        $stmt = $db->prepare("DELETE FROM kali_face_encodings WHERE name = :name");
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->execute();
        $affected = $db->changes();
        echo json_encode(['success' => true, 'deleted' => $affected]);
        $db->close(); exit;
    }

    if ($action === 'delete_encoding') {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid ID']);
            $db->close(); exit;
        }
        $stmt = $db->prepare("DELETE FROM kali_face_encodings WHERE id = :id");
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->execute();
        echo json_encode(['success' => true, 'deleted' => $db->changes()]);
        $db->close(); exit;
    }

    if ($action === 'register_face') {
        $name = trim($input['name'] ?? '');
        $imageBase64 = $input['image_base64'] ?? '';
        $filename = $input['filename'] ?? 'upload.jpg';
        if (empty($name) || empty($imageBase64)) {
            echo json_encode(['success' => false, 'error' => 'Name and image required']);
            $db->close(); exit;
        }
        // Save image to temp
        $tmpPath = sys_get_temp_dir() . '/face_reg_' . uniqid() . '.' . pathinfo($filename, PATHINFO_EXTENSION);
        file_put_contents($tmpPath, base64_decode($imageBase64));

        $faceScript = '/home/kali/.openclaw/workspace/kali_face_id.py';
        $cmd = 'python3 ' . escapeshellarg($faceScript) . ' register --name ' . escapeshellarg($name) . ' --image ' . escapeshellarg($tmpPath) . ' 2>&1';
        $output = shell_exec($cmd) ?? '';
        @unlink($tmpPath);

        $success = strpos($output, '✅') !== false || strpos($output, 'Registered') !== false;
        echo json_encode(['success' => $success, 'output' => trim($output)]);
        $db->close(); exit;
    }

    $db->close();
    echo json_encode(['success' => false, 'error' => 'Unknown action']);
    exit;
}

// === Serve face thumbnail (GET) ===
if (isset($_GET['thumb'])) {
    $name = basename($_GET['name'] ?? '');
    $file = basename($_GET['thumb']);
    $facePath = '/home/kali/.openclaw/workspace/face_db/known_faces/' . $name . '/' . $file;
    // Fallback: check uploads dir
    if (!file_exists($facePath)) {
        $facePath = __DIR__ . '/uploads/' . $file;
    }
    if (!file_exists($facePath)) {
        http_response_code(404);
        die('Not found');
    }
    $ext = strtolower(pathinfo($facePath, PATHINFO_EXTENSION));
    $mime = ['png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp'][$ext] ?? 'image/jpeg';
    header('Content-Type: ' . $mime);
    header('Cache-Control: public, max-age=3600');
    readfile($facePath);
    exit;
}

require_once 'includes/header.php';
?>

<style>
.fdb-header { display:flex; align-items:center; justify-content:space-between; margin-bottom:16px; }
.fdb-title { font-size:1.1rem; font-weight:700; color:#a78bfa; }
.fdb-stats { font-size:0.8rem; color:var(--text-muted); }
.fdb-grid { display:flex; flex-direction:column; gap:8px; }
.fdb-person {
    background:var(--bg-card); border:1px solid var(--border); border-radius:var(--radius-lg);
    padding:16px; transition:border-color 0.2s;
}
.fdb-person:hover { border-color:#a78bfa; }
.fdb-person-header { display:flex; align-items:center; justify-content:space-between; margin-bottom:10px; }
.fdb-person-name { font-size:0.95rem; font-weight:700; color:var(--text-primary); }
.fdb-person-count { font-size:0.72rem; color:var(--text-muted); background:var(--bg-secondary); padding:2px 8px; border-radius:10px; }
.fdb-person-actions { display:flex; gap:6px; }
.fdb-btn {
    padding:5px 12px; font-size:0.75rem; border:1px solid var(--border); border-radius:6px;
    background:var(--bg-secondary); color:var(--text-secondary); cursor:pointer; transition:all 0.2s;
}
.fdb-btn:hover { border-color:var(--accent); color:var(--accent); }
.fdb-btn.danger:hover { border-color:#ef4444; color:#ef4444; }
.fdb-encodings { display:flex; flex-wrap:wrap; gap:8px; margin-top:8px; }
.fdb-enc {
    display:flex; align-items:center; gap:8px; padding:6px 10px;
    background:var(--bg-primary); border:1px solid var(--border); border-radius:6px; font-size:0.78rem;
}
.fdb-enc-img { width:40px; height:40px; border-radius:4px; object-fit:cover; background:#222; }
.fdb-enc-info { color:var(--text-muted); }
.fdb-enc-del { background:none; border:none; cursor:pointer; color:var(--text-muted); font-size:0.8rem; padding:2px; }
.fdb-enc-del:hover { color:#ef4444; }
.fdb-empty { text-align:center; padding:60px 20px; color:var(--text-muted); }
.fdb-empty-icon { font-size:3rem; margin-bottom:12px; }
.fdb-register-zone {
    background:var(--bg-card); border:2px dashed var(--border); border-radius:var(--radius-lg);
    padding:24px; text-align:center; cursor:pointer; transition:all 0.2s; margin-bottom:16px;
}
.fdb-register-zone:hover { border-color:#a78bfa; background:rgba(167,139,250,0.05); }
.fdb-register-zone.dragover { border-color:#a78bfa; background:rgba(167,139,250,0.1); }
</style>

<!-- Register Zone -->
<div class="fdb-register-zone" id="registerZone" onclick="document.getElementById('regFileInput').click()">
    <div style="font-size:2rem;">📸</div>
    <div style="font-size:0.85rem; color:var(--text-secondary); margin-top:6px;">Drop a photo here or click to register a new face</div>
    <input type="file" id="regFileInput" accept="image/*" style="display:none" onchange="handleRegisterFile(this)">
</div>

<div class="fdb-header">
    <div>
        <div class="fdb-title">🔍 Face ID Database</div>
        <div class="fdb-stats" id="fdbStats">Loading...</div>
    </div>
    <div style="display:flex;gap:8px;">
        <a href="knowledge.php" class="fdb-btn">← Knowledge</a>
    </div>
</div>

<div class="fdb-grid" id="fdbGrid">
    <div class="fdb-empty"><div class="fdb-empty-icon">⏳</div>Loading faces...</div>
</div>

<?php require_once 'includes/footer.php'; ?>

<script>
const registerZone = document.getElementById('registerZone');
registerZone.addEventListener('dragover', e => { e.preventDefault(); registerZone.classList.add('dragover'); });
registerZone.addEventListener('dragleave', () => registerZone.classList.remove('dragover'));
registerZone.addEventListener('drop', e => {
    e.preventDefault();
    registerZone.classList.remove('dragover');
    if (e.dataTransfer.files.length) registerFace(e.dataTransfer.files[0]);
});

function handleRegisterFile(input) {
    if (input.files.length) registerFace(input.files[0]);
    input.value = '';
}

async function registerFace(file) {
    const name = prompt('Enter the person\'s name:');
    if (!name || !name.trim()) return;

    const base64 = await new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result.split(',')[1]);
        reader.onerror = reject;
        reader.readAsDataURL(file);
    });

    registerZone.innerHTML = '<div style="color:var(--accent);">⏳ Registering face...</div>';

    try {
        const resp = await fetch('face_db.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'register_face', name: name.trim(), image_base64: base64, filename: file.name})
        });
        const data = await resp.json();
        if (data.success) {
            registerZone.innerHTML = '<div style="color:#22c55e;">✅ ' + data.output + '</div>';
            setTimeout(() => {
                registerZone.innerHTML = '<div style="font-size:2rem;">📸</div><div style="font-size:0.85rem;color:var(--text-secondary);margin-top:6px;">Drop a photo here or click to register a new face</div><input type="file" id="regFileInput" accept="image/*" style="display:none" onchange="handleRegisterFile(this)">';
                loadFaces();
            }, 2000);
        } else {
            registerZone.innerHTML = '<div style="color:#ef4444;">❌ ' + (data.output || data.error) + '</div>';
            setTimeout(() => location.reload(), 3000);
        }
    } catch (e) {
        registerZone.innerHTML = '<div style="color:#ef4444;">❌ Error: ' + e.message + '</div>';
        setTimeout(() => location.reload(), 3000);
    }
}

async function loadFaces() {
    try {
        const resp = await fetch('face_db.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'list_faces'})
        });
        const data = await resp.json();
        if (!data.success) throw new Error(data.error);

        const faces = data.faces;
        document.getElementById('fdbStats').textContent = faces.length + ' people · ' + data.total + ' encodings';

        if (!faces.length) {
            document.getElementById('fdbGrid').innerHTML = '<div class="fdb-empty"><div class="fdb-empty-icon">👤</div>No faces registered yet.<br>Drop a photo above to get started.</div>';
            return;
        }

        let html = '';
        for (const person of faces) {
            const encCount = person.encodings.length;
            html += `<div class="fdb-person">
                <div class="fdb-person-header">
                    <div>
                        <span class="fdb-person-name">👤 ${esc(person.name)}</span>
                        <span class="fdb-person-count">${encCount} encoding${encCount > 1 ? 's' : ''}</span>
                        ${person.contact_id ? '<span class="fdb-person-count" style="margin-left:4px;">📇 Contact #' + person.contact_id + '</span>' : ''}
                    </div>
                    <div class="fdb-person-actions">
                        <button class="fdb-btn" onclick="renameFace('${esc(person.name)}')">✏️ Rename</button>
                        <button class="fdb-btn danger" onclick="deleteFace('${esc(person.name)}')">🗑️ Delete All</button>
                    </div>
                </div>
                <div class="fdb-encodings">`;
            for (const enc of person.encodings) {
                const src = enc.source_image || '';
                const date = enc.created_at ? new Date(enc.created_at).toLocaleDateString() : '?';
                const imgTag = src ? `<img class="fdb-enc-img" src="face_db.php?thumb=${encodeURIComponent(src)}&name=${encodeURIComponent(person.name)}" onerror="this.style.display='none'" onclick="showFullImage(this.src, '${esc(person.name)}')" style="cursor:zoom-in">` : '';
                html += `<div class="fdb-enc">
                    ${imgTag}
                    <div class="fdb-enc-info">
                        <div>#${enc.id} · ${date}</div>
                        ${src ? '<div style="font-size:0.7rem;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(src.split('/').pop()) + '</div>' : ''}
                    </div>
                    <button class="fdb-enc-del" onclick="deleteEncoding(${enc.id})" title="Delete this encoding">✕</button>
                </div>`;
            }
            html += `</div></div>`;
        }
        document.getElementById('fdbGrid').innerHTML = html;
    } catch (e) {
        document.getElementById('fdbGrid').innerHTML = '<div class="fdb-empty"><div class="fdb-empty-icon">❌</div>Error: ' + e.message + '</div>';
    }
}

function esc(s) { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

async function renameFace(oldName) {
    const newName = prompt('Rename "' + oldName + '" to:', oldName);
    if (!newName || newName.trim() === oldName) return;
    const resp = await fetch('face_db.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'rename_face', old_name: oldName, new_name: newName.trim()})
    });
    const data = await resp.json();
    if (data.success) loadFaces();
    else alert('Rename failed: ' + (data.error || 'unknown'));
}

async function deleteFace(name) {
    if (!confirm('Delete ALL encodings for "' + name + '"? This cannot be undone.')) return;
    const resp = await fetch('face_db.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'delete_face', name: name})
    });
    const data = await resp.json();
    if (data.success) loadFaces();
    else alert('Delete failed: ' + (data.error || 'unknown'));
}

async function deleteEncoding(id) {
    if (!confirm('Delete this single encoding?')) return;
    const resp = await fetch('face_db.php', {
        method: 'POST', headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action: 'delete_encoding', id: id})
    });
    const data = await resp.json();
    if (data.success) loadFaces();
    else alert('Delete failed: ' + (data.error || 'unknown'));
}

// Load on page ready
loadFaces();

function showFullImage(src, name) {
    const overlay = document.createElement('div');
    overlay.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.85);z-index:9999;display:flex;align-items:center;justify-content:center;flex-direction:column;cursor:pointer;';
    overlay.onclick = () => overlay.remove();
    const label = document.createElement('div');
    label.textContent = name;
    label.style.cssText = 'color:#fff;font-size:1rem;font-weight:600;margin-bottom:12px;';
    const img = document.createElement('img');
    img.src = src;
    img.style.cssText = 'max-width:90vw;max-height:80vh;border-radius:8px;box-shadow:0 8px 32px rgba(0,0,0,0.5);';
    overlay.appendChild(label);
    overlay.appendChild(img);
    document.body.appendChild(overlay);
    document.addEventListener('keydown', function handler(e) {
        if (e.key === 'Escape') { overlay.remove(); document.removeEventListener('keydown', handler); }
    });
}
</script>
