<?php
require_once __DIR__ . "/../inc/db.php";
require_once __DIR__ . "/../inc/auth.php";

$pdo = get_db();
$user = current_user();
$error = "";

if (!$user && ($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
    $email = trim((string)($_POST["email"] ?? ""));
    $password = (string)($_POST["password"] ?? "");

    $authenticated = authenticate_user($pdo, $email, $password);
    if ($authenticated) {
        login_user($authenticated);
        redirect(app_url("index.php"));
    }
    $error = "Email atau password salah.";
}

$pages = [
    "dashboard" => [
        "label" => "Dashboard",
        "icon" => "▦",
        "roles" => ["adm", "usr"],
        "title" => "Ringkasan Dashboard",
        "desc" => "Informasi umum mengenai chatbot Sumbawa Digital Ranch.",
    ],
    "users" => [
        "label" => "User",
        "icon" => "◉",
        "roles" => ["adm"],
        "title" => "Kelola User",
        "desc" => "CRUD user dengan tipe 'usr'. Hanya administrator yang dapat mengakses halaman ini.",
    ],
    "topics" => [
        "label" => "Topik",
        "icon" => "▤",
        "roles" => ["adm"],
        "title" => "Kelola Topik",
        "desc" => "CRUD data topik yang digunakan chatbot.",
    ],
    "knowledge" => [
        "label" => "Pengetahuan",
        "icon" => "◫",
        "roles" => ["adm", "usr"],
        "title" => "Pengetahuan Chatbot",
        "desc" => "Kelola pasangan input-response. Satu input dapat memiliki banyak response.",
    ],
    "experts" => [
        "label" => "Ahli",
        "icon" => "◇",
        "roles" => ["adm"],
        "title" => "Hak Akses Ahli",
        "desc" => "Berikan hak akses user tipe 'usr' ke topik tertentu.",
    ],
    "clients" => [
        "label" => "Klien",
        "icon" => "⬡",
        "roles" => ["adm"],
        "title" => "Kelola Klien API",
        "desc" => "CRUD client pengakses API, termasuk status aktif dan hit.",
    ],
    "password" => [
        "label" => "Ganti Password",
        "icon" => "⚿",
        "roles" => ["adm", "usr"],
        "title" => "Ganti Password",
        "desc" => "Ubah password akun Anda.",
    ],
];

$page = isset($_GET["page"]) ? (string)$_GET["page"] : "dashboard";
if (!isset($pages[$page])) {
    $page = "dashboard";
}
$currentPage = $pages[$page];
$allowed = $user ? has_role($user, $currentPage["roles"]) : false;

$userNotice = "";
$userError = "";
$userSearch = "";
$userList = [];
$userForm = ["id" => 0, "name" => "", "real_name" => "", "email" => ""];
$editMode = false;

if ($user && $page === "users" && $allowed) {
    $userSearch = trim((string)($_GET["q"] ?? ""));

    $msg = (string)($_GET["msg"] ?? "");
    if ($msg === "created") {
        $userNotice = "User berhasil ditambahkan.";
    } elseif ($msg === "updated") {
        $userNotice = "User berhasil diperbarui.";
    } elseif ($msg === "deleted") {
        $userNotice = "User berhasil dihapus.";
    }

    $editId = (int)($_GET["edit"] ?? 0);

    if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
        verify_csrf();
        $action = (string)($_POST["action"] ?? "");

        if ($action === "create" || $action === "update") {
            $id = (int)($_POST["id"] ?? 0);
            $name = trim((string)($_POST["name"] ?? ""));
            $realName = trim((string)($_POST["real_name"] ?? ""));
            $email = strtolower(trim((string)($_POST["email"] ?? "")));
            $password = (string)($_POST["password"] ?? "");

            $userForm = [
                "id" => $id,
                "name" => $name,
                "real_name" => $realName,
                "email" => $email,
            ];
            $editMode = $id > 0;

            if ($action === "update" && $id <= 0) {
                $userError = "User yang akan diubah tidak ditemukan.";
            } elseif ($name === "" || !preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $name)) {
                $userError = "Nama user wajib 3–50 karakter (huruf, angka, titik, garis bawah, atau strip).";
            } elseif ($realName === "" || mb_strlen($realName) > 100) {
                $userError = "Nama lengkap wajib diisi (maksimal 100 karakter).";
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 50) {
                $userError = "Email tidak valid (maksimal 50 karakter).";
            } elseif ($action === "create" && $password === "") {
                $userError = "Password wajib diisi untuk user baru.";
            } elseif ($password !== "" && strlen($password) < 8) {
                $userError = "Password minimal 8 karakter.";
            }

            if ($userError === "") {
                $stmt = $pdo->prepare(
                    "SELECT id FROM users
                     WHERE (LOWER(name) = LOWER(:name) OR LOWER(email) = LOWER(:email))
                       AND id <> :id
                     LIMIT 1"
                );
                $stmt->execute([
                    ":name" => $name,
                    ":email" => $email,
                    ":id" => $id,
                ]);
                if ($stmt->fetchColumn()) {
                    $userError = "Nama atau email sudah digunakan.";
                }
            }

            if ($userError === "") {
                try {
                    if ($action === "create") {
                        $stmt = $pdo->prepare(
                            "INSERT INTO users (name, real_name, password, email, role)
                             VALUES (:name, :real_name, :password, :email, 'usr')"
                        );
                        $stmt->execute([
                            ":name" => $name,
                            ":real_name" => $realName,
                            ":password" => password_hash($password, AUTH_PASSWORD_ALGO),
                            ":email" => $email,
                        ]);
                        redirect(app_url("index.php?page=users&msg=created"));
                    }

                    $stmt = $pdo->prepare("SELECT id FROM users WHERE id = :id AND role = 'usr' LIMIT 1");
                    $stmt->execute([":id" => $id]);
                    if (!$stmt->fetchColumn()) {
                        $userError = "User tidak ditemukan atau bukan tipe 'usr'.";
                    } else {
                        $stmt = $pdo->prepare(
                            "UPDATE users SET name = :name, real_name = :real_name, email = :email
                             WHERE id = :id AND role = 'usr'"
                        );
                        $stmt->execute([
                            ":name" => $name,
                            ":real_name" => $realName,
                            ":email" => $email,
                            ":id" => $id,
                        ]);

                        if ($password !== "") {
                            $stmt = $pdo->prepare("UPDATE users SET password = :password WHERE id = :id AND role = 'usr'");
                            $stmt->execute([
                                ":password" => password_hash($password, AUTH_PASSWORD_ALGO),
                                ":id" => $id,
                            ]);
                        }
                        redirect(app_url("index.php?page=users&msg=updated"));
                    }
                } catch (PDOException $e) {
                    $userError = "Gagal menyimpan user. Pastikan nama dan email belum digunakan.";
                }
            }
        } elseif ($action === "delete") {
            $id = (int)($_POST["id"] ?? 0);
            $stmt = $pdo->prepare("SELECT id FROM users WHERE id = :id AND role = 'usr' LIMIT 1");
            $stmt->execute([":id" => $id]);

            if (!$stmt->fetchColumn()) {
                $userError = "User tidak ditemukan atau bukan tipe 'usr'.";
            } else {
                $stmt = $pdo->prepare("DELETE FROM users WHERE id = :id AND role = 'usr'");
                $stmt->execute([":id" => $id]);
                redirect(app_url("index.php?page=users&msg=deleted"));
            }
        } else {
            $userError = "Aksi tidak dikenal.";
        }
    } elseif ($editId > 0) {
        $stmt = $pdo->prepare("SELECT id, name, real_name, email FROM users WHERE id = :id AND role = 'usr' LIMIT 1");
        $stmt->execute([":id" => $editId]);
        $editUser = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($editUser) {
            $userForm = [
                "id" => (int)$editUser["id"],
                "name" => (string)$editUser["name"],
                "real_name" => (string)$editUser["real_name"],
                "email" => (string)$editUser["email"],
            ];
            $editMode = true;
        } else {
            $userError = "User tidak ditemukan atau bukan tipe 'usr'.";
        }
    }

    $sql = "SELECT id, name, real_name, email, created_at FROM users WHERE role = 'usr'";
    $params = [];
    if ($userSearch !== "") {
        $sql .= " AND (LOWER(name) LIKE :q OR LOWER(real_name) LIKE :q OR LOWER(email) LIKE :q)";
        $params[":q"] = "%" . strtolower($userSearch) . "%";
    }
    $sql .= " ORDER BY id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $userList = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$topicNotice = "";
$topicError = "";
$topicSearch = "";
$topicList = [];
$topicForm = ["id" => 0, "topic" => "", "description" => ""];
$topicEditMode = false;

if ($user && $page === "topics" && $allowed) {
    $topicSearch = trim((string)($_GET["q"] ?? ""));

    $msg = (string)($_GET["msg"] ?? "");
    if ($msg === "created") {
        $topicNotice = "Topik berhasil ditambahkan.";
    } elseif ($msg === "updated") {
        $topicNotice = "Topik berhasil diperbarui.";
    } elseif ($msg === "deleted") {
        $topicNotice = "Topik berhasil dihapus.";
    }

    $topicEditId = (int)($_GET["edit"] ?? 0);

    if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
        verify_csrf();
        $action = (string)($_POST["action"] ?? "");

        if ($action === "create" || $action === "update") {
            $id = (int)($_POST["id"] ?? 0);
            $topic = trim((string)($_POST["topic"] ?? ""));
            $description = trim((string)($_POST["description"] ?? ""));

            $topicForm = [
                "id" => $id,
                "topic" => $topic,
                "description" => $description,
            ];
            $topicEditMode = $id > 0;

            if ($action === "update" && $id <= 0) {
                $topicError = "Topik yang akan diubah tidak ditemukan.";
            } elseif ($topic === "" || !preg_match('/^[A-Za-z0-9 _-]{2,15}$/', $topic)) {
                $topicError = "Nama topik wajib 2–15 karakter (huruf, angka, spasi, garis bawah, atau strip).";
            } elseif (mb_strlen($description) > 500) {
                $topicError = "Deskripsi maksimal 500 karakter.";
            }

            if ($topicError === "" && $action === "update") {
                $stmt = $pdo->prepare("SELECT topic FROM topics WHERE id = :id LIMIT 1");
                $stmt->execute([":id" => $id]);
                $existingTopic = $stmt->fetchColumn();
                if ($existingTopic === false) {
                    $topicError = "Topik tidak ditemukan.";
                } elseif (strtolower((string)$existingTopic) === "umum" && strtolower($topic) !== "umum") {
                    $topicError = "Topik default 'umum' tidak dapat diubah namanya.";
                }
            }

            if ($topicError === "") {
                $stmt = $pdo->prepare(
                    "SELECT id FROM topics
                     WHERE LOWER(topic) = LOWER(:topic) AND id <> :id
                     LIMIT 1"
                );
                $stmt->execute([
                    ":topic" => $topic,
                    ":id" => $id,
                ]);
                if ($stmt->fetchColumn()) {
                    $topicError = "Nama topik sudah digunakan.";
                }
            }

            if ($topicError === "") {
                try {
                    if ($action === "create") {
                        $stmt = $pdo->prepare("INSERT INTO topics (topic, description) VALUES (:topic, :description)");
                        $stmt->execute([
                            ":topic" => $topic,
                            ":description" => $description !== "" ? $description : null,
                        ]);
                        redirect(app_url("index.php?page=topics&msg=created"));
                    }

                    $stmt = $pdo->prepare("UPDATE topics SET topic = :topic, description = :description WHERE id = :id");
                    $stmt->execute([
                        ":topic" => $topic,
                        ":description" => $description !== "" ? $description : null,
                        ":id" => $id,
                    ]);
                    redirect(app_url("index.php?page=topics&msg=updated"));
                } catch (PDOException $e) {
                    $topicError = "Gagal menyimpan topik. Pastikan nama topik belum digunakan.";
                }
            }
        } elseif ($action === "delete") {
            $id = (int)($_POST["id"] ?? 0);

            $stmt = $pdo->prepare("SELECT topic FROM topics WHERE id = :id LIMIT 1");
            $stmt->execute([":id" => $id]);
            $topicName = $stmt->fetchColumn();

            if ($topicName === false) {
                $topicError = "Topik tidak ditemukan.";
            } elseif (strtolower((string)$topicName) === "umum") {
                $topicError = "Topik default 'umum' tidak dapat dihapus.";
            } else {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM chat_inputs WHERE topics_id = :id");
                $stmt->execute([":id" => $id]);
                if ((int)$stmt->fetchColumn() > 0) {
                    $topicError = "Topik masih memiliki pengetahuan. Hapus atau pindahkan input-response terlebih dahulu.";
                } else {
                    $stmt = $pdo->prepare("DELETE FROM topics WHERE id = :id");
                    $stmt->execute([":id" => $id]);
                    redirect(app_url("index.php?page=topics&msg=deleted"));
                }
            }
        } else {
            $topicError = "Aksi tidak dikenal.";
        }
    } elseif ($topicEditId > 0) {
        $stmt = $pdo->prepare("SELECT id, topic, description FROM topics WHERE id = :id LIMIT 1");
        $stmt->execute([":id" => $topicEditId]);
        $editTopic = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($editTopic) {
            $topicForm = [
                "id" => (int)$editTopic["id"],
                "topic" => (string)$editTopic["topic"],
                "description" => (string)($editTopic["description"] ?? ""),
            ];
            $topicEditMode = true;
        } else {
            $topicError = "Topik tidak ditemukan.";
        }
    }

    $sql = "SELECT t.id, t.topic, t.description, t.created_at,
                   (SELECT COUNT(*) FROM chat_inputs ci WHERE ci.topics_id = t.id) AS input_count
            FROM topics t";
    $params = [];
    if ($topicSearch !== "") {
        $sql .= " WHERE (LOWER(t.topic) LIKE :q OR LOWER(COALESCE(t.description, '')) LIKE :q)";
        $params[":q"] = "%" . strtolower($topicSearch) . "%";
    }
    $sql .= " ORDER BY t.topic ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $topicList = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$expertNotice = "";
$expertError = "";
$expertList = [];
$expertTopics = [];
$selectedExpertId = 0;
$expertSelection = [];
$selectedExpert = null;

if ($user && $page === "experts" && $allowed) {
    $msg = (string)($_GET["msg"] ?? "");
    if ($msg === "saved") {
        $expertNotice = "Hak akses ahli berhasil disimpan.";
    }

    if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
        verify_csrf();
        $action = (string)($_POST["action"] ?? "");

        if ($action === "save") {
            $expertId = (int)($_POST["user_id"] ?? 0);
            $rawTopics = $_POST["topics"] ?? [];
            if (!is_array($rawTopics)) {
                $rawTopics = [];
            }

            $stmt = $pdo->prepare("SELECT id, name, real_name FROM users WHERE id = :id AND role = 'usr' LIMIT 1");
            $stmt->execute([":id" => $expertId]);
            $expertRow = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$expertRow) {
                $expertError = "Ahli tidak ditemukan atau bukan tipe 'usr'.";
            } else {
                $validTopicIds = [];
                foreach ($pdo->query("SELECT id FROM topics")->fetchAll(PDO::FETCH_COLUMN) as $topicId) {
                    $validTopicIds[(int)$topicId] = true;
                }

                $selected = [];
                foreach ($rawTopics as $rawId) {
                    $tid = (int)$rawId;
                    if ($tid > 0 && isset($validTopicIds[$tid])) {
                        $selected[$tid] = true;
                    }
                }

                try {
                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare("DELETE FROM manages WHERE users_id = :id");
                    $stmt->execute([":id" => $expertId]);

                    if (!empty($selected)) {
                        $insert = $pdo->prepare("INSERT INTO manages (topics_id, users_id) VALUES (:topics_id, :users_id)");
                        foreach (array_keys($selected) as $tid) {
                            $insert->execute([
                                ":topics_id" => $tid,
                                ":users_id" => $expertId,
                            ]);
                        }
                    }

                    $pdo->commit();
                    redirect(app_url("index.php?page=experts&user=" . $expertId . "&msg=saved"));
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $expertError = "Gagal menyimpan hak akses. Silakan coba lagi.";
                }
            }
        } else {
            $expertError = "Aksi tidak dikenal.";
        }
    }

    $selectedExpertId = (int)($_GET["user"] ?? 0);

    $expertList = $pdo->query(
        "SELECT u.id, u.name, u.real_name, u.email,
                (SELECT COUNT(*) FROM manages m WHERE m.users_id = u.id) AS topic_count
         FROM users u
         WHERE u.role = 'usr'
         ORDER BY u.real_name ASC, u.name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $expertTopics = $pdo->query("SELECT id, topic, description FROM topics ORDER BY topic ASC")->fetchAll(PDO::FETCH_ASSOC);

    if ($selectedExpertId > 0) {
        $stmt = $pdo->prepare("SELECT id, name, real_name, email FROM users WHERE id = :id AND role = 'usr' LIMIT 1");
        $stmt->execute([":id" => $selectedExpertId]);
        $selectedExpert = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($selectedExpert) {
            $stmt = $pdo->prepare("SELECT topics_id FROM manages WHERE users_id = :id");
            $stmt->execute([":id" => $selectedExpertId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $tid) {
                $expertSelection[(int)$tid] = true;
            }
        } else {
            $expertError = "Ahli tidak ditemukan atau bukan tipe 'usr'.";
        }
    }
}

$clientNotice = "";
$clientError = "";
$clientSearch = "";
$clientList = [];
$clientForm = ["id" => 0, "name" => "", "email" => "", "active" => 1, "api_key" => ""];
$clientEditMode = false;

if ($user && $page === "clients" && $allowed) {
    $clientSearch = trim((string)($_GET["q"] ?? ""));

    $msg = (string)($_GET["msg"] ?? "");
    if ($msg === "created") {
        $clientNotice = "Klien berhasil ditambahkan. API key sudah dibuat otomatis.";
    } elseif ($msg === "updated") {
        $clientNotice = "Data klien berhasil diperbarui.";
    } elseif ($msg === "regenerated") {
        $clientNotice = "API key klien berhasil dibuat ulang.";
    } elseif ($msg === "deleted") {
        $clientNotice = "Klien berhasil dihapus.";
    }

    $clientEditId = (int)($_GET["edit"] ?? 0);

    if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
        verify_csrf();
        $action = (string)($_POST["action"] ?? "");

        if ($action === "create" || $action === "update") {
            $id = (int)($_POST["id"] ?? 0);
            $name = trim((string)($_POST["name"] ?? ""));
            $email = strtolower(trim((string)($_POST["email"] ?? "")));
            $active = isset($_POST["active"]) ? 1 : 0;
            $regenerate = isset($_POST["regenerate_key"]);

            $clientForm = [
                "id" => $id,
                "name" => $name,
                "email" => $email,
                "active" => $active,
                "api_key" => "",
            ];
            $clientEditMode = $id > 0;

            if ($action === "update" && $id > 0) {
                $stmt = $pdo->prepare("SELECT api_key FROM clients WHERE id = :id LIMIT 1");
                $stmt->execute([":id" => $id]);
                $clientForm["api_key"] = (string)($stmt->fetchColumn() ?: "");
            }

            if ($action === "update" && $id <= 0) {
                $clientError = "Klien yang akan diubah tidak ditemukan.";
            } elseif ($name === "" || mb_strlen($name) > 100) {
                $clientError = "Nama klien wajib diisi (maksimal 100 karakter).";
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 50) {
                $clientError = "Email tidak valid (maksimal 50 karakter).";
            }

            if ($clientError === "") {
                $stmt = $pdo->prepare(
                    "SELECT id FROM clients
                     WHERE (LOWER(name) = LOWER(:name) OR LOWER(email) = LOWER(:email))
                       AND id <> :id
                     LIMIT 1"
                );
                $stmt->execute([
                    ":name" => $name,
                    ":email" => $email,
                    ":id" => $id,
                ]);
                if ($stmt->fetchColumn()) {
                    $clientError = "Nama atau email klien sudah digunakan.";
                }
            }

            if ($clientError === "") {
                try {
                    if ($action === "create") {
                        $stmt = $pdo->prepare(
                            "INSERT INTO clients (name, email, api_key, active)
                             VALUES (:name, :email, :api_key, :active)"
                        );
                        $stmt->execute([
                            ":name" => $name,
                            ":email" => $email,
                            ":api_key" => bin2hex(random_bytes(32)),
                            ":active" => $active,
                        ]);
                        redirect(app_url("index.php?page=clients&msg=created"));
                    }

                    $stmt = $pdo->prepare("SELECT id FROM clients WHERE id = :id LIMIT 1");
                    $stmt->execute([":id" => $id]);
                    if (!$stmt->fetchColumn()) {
                        $clientError = "Klien tidak ditemukan.";
                    } elseif ($regenerate) {
                        $stmt = $pdo->prepare(
                            "UPDATE clients
                             SET name = :name, email = :email, active = :active, api_key = :api_key
                             WHERE id = :id"
                        );
                        $stmt->execute([
                            ":name" => $name,
                            ":email" => $email,
                            ":active" => $active,
                            ":api_key" => bin2hex(random_bytes(32)),
                            ":id" => $id,
                        ]);
                        redirect(app_url("index.php?page=clients&msg=regenerated"));
                    } else {
                        $stmt = $pdo->prepare(
                            "UPDATE clients
                             SET name = :name, email = :email, active = :active
                             WHERE id = :id"
                        );
                        $stmt->execute([
                            ":name" => $name,
                            ":email" => $email,
                            ":active" => $active,
                            ":id" => $id,
                        ]);
                        redirect(app_url("index.php?page=clients&msg=updated"));
                    }
                } catch (PDOException $e) {
                    $clientError = "Gagal menyimpan klien. Pastikan nama dan email belum digunakan.";
                }
            }
        } elseif ($action === "delete") {
            $id = (int)($_POST["id"] ?? 0);
            $stmt = $pdo->prepare("SELECT id FROM clients WHERE id = :id LIMIT 1");
            $stmt->execute([":id" => $id]);

            if (!$stmt->fetchColumn()) {
                $clientError = "Klien tidak ditemukan.";
            } else {
                $stmt = $pdo->prepare("DELETE FROM clients WHERE id = :id");
                $stmt->execute([":id" => $id]);
                redirect(app_url("index.php?page=clients&msg=deleted"));
            }
        } else {
            $clientError = "Aksi tidak dikenal.";
        }
    } elseif ($clientEditId > 0) {
        $stmt = $pdo->prepare("SELECT id, name, email, api_key, active FROM clients WHERE id = :id LIMIT 1");
        $stmt->execute([":id" => $clientEditId]);
        $editClient = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($editClient) {
            $clientForm = [
                "id" => (int)$editClient["id"],
                "name" => (string)$editClient["name"],
                "email" => (string)$editClient["email"],
                "active" => (int)$editClient["active"],
                "api_key" => (string)$editClient["api_key"],
            ];
            $clientEditMode = true;
        } else {
            $clientError = "Klien tidak ditemukan.";
        }
    }

    $sql = "SELECT id, name, email, api_key, active, hit, created_at FROM clients";
    $params = [];
    if ($clientSearch !== "") {
        $sql .= " WHERE (LOWER(name) LIKE :q OR LOWER(email) LIKE :q)";
        $params[":q"] = "%" . strtolower($clientSearch) . "%";
    }
    $sql .= " ORDER BY id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $clientList = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$knowledgeNotice = "";
$knowledgeError = "";
$knowledgeTopics = [];
$knowledgeTopicId = 0;
$knowledgeSearch = "";
$knowledgeInputs = [];
$knowledgeEditId = 0;
$knowledgeFormInput = "";
$knowledgeFormResponses = [""];
$knowledgeEditInput = null;
$knowledgeEditResponses = [];

$passwordNotice = "";
$passwordError = "";

if ($user && $page === "password" && $allowed && ($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
    verify_csrf();
    $action = (string)($_POST["action"] ?? "");

    if ($action === "change_password") {
        $currentPassword = (string)($_POST["current_password"] ?? "");
        $newPassword = (string)($_POST["new_password"] ?? "");
        $confirmPassword = (string)($_POST["confirm_password"] ?? "");

        $stmt = $pdo->prepare("SELECT password FROM users WHERE id = :id LIMIT 1");
        $stmt->execute([":id" => $user["id"]]);
        $hash = $stmt->fetchColumn();

        if ($hash === false) {
            $passwordError = "Akun tidak ditemukan. Silakan login ulang.";
        } elseif (!password_verify($currentPassword, (string)$hash)) {
            $passwordError = "Password saat ini salah.";
        } elseif (strlen($newPassword) < 8) {
            $passwordError = "Password baru minimal 8 karakter.";
        } elseif ($newPassword !== $confirmPassword) {
            $passwordError = "Konfirmasi password baru tidak cocok.";
        } elseif (password_verify($newPassword, (string)$hash)) {
            $passwordError = "Password baru harus berbeda dari password saat ini.";
        } else {
            $stmt = $pdo->prepare("UPDATE users SET password = :password WHERE id = :id");
            $stmt->execute([
                ":password" => password_hash($newPassword, AUTH_PASSWORD_ALGO),
                ":id" => $user["id"],
            ]);
            redirect(app_url("index.php?page=password&msg=changed"));
        }
    } else {
        $passwordError = "Aksi tidak dikenal.";
    }
}

if ($user && $page === "password" && $allowed && (string)($_GET["msg"] ?? "") === "changed") {
    $passwordNotice = "Password berhasil diubah.";
}

if ($user && $page === "knowledge" && $allowed) {
    if (has_role($user, ["adm"])) {
        $knowledgeTopics = $pdo->query("SELECT id, topic FROM topics ORDER BY topic ASC")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $pdo->prepare(
            "SELECT t.id, t.topic
             FROM topics t
             JOIN manages m ON m.topics_id = t.id
             WHERE m.users_id = :id
             ORDER BY t.topic ASC"
        );
        $stmt->execute([":id" => $user["id"]]);
        $knowledgeTopics = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $allowedTopicIds = [];
    foreach ($knowledgeTopics as $topicRow) {
        $allowedTopicIds[(int)$topicRow["id"]] = true;
    }

    $requestedTopicId = (int)($_POST["topics_id"] ?? ($_GET["topic"] ?? 0));
    if ($requestedTopicId > 0 && isset($allowedTopicIds[$requestedTopicId])) {
        $knowledgeTopicId = $requestedTopicId;
    } elseif (!empty($knowledgeTopics)) {
        $knowledgeTopicId = (int)$knowledgeTopics[0]["id"];
    }

    $knowledgeSearch = trim((string)($_GET["q"] ?? ""));

    $msg = (string)($_GET["msg"] ?? "");
    if ($msg === "created") {
        $knowledgeNotice = "Pengetahuan berhasil ditambahkan.";
    } elseif ($msg === "updated") {
        $knowledgeNotice = "Pengetahuan berhasil diperbarui.";
    } elseif ($msg === "deleted") {
        $knowledgeNotice = "Pengetahuan berhasil dihapus.";
    }

    $knowledgeEditId = (int)($_GET["edit"] ?? 0);

    if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
        verify_csrf();
        $action = (string)($_POST["action"] ?? "");

        $postTopicId = (int)($_POST["topics_id"] ?? 0);
        $canPostTopic = $postTopicId > 0 && isset($allowedTopicIds[$postTopicId]);

        if (!$canPostTopic) {
            $knowledgeError = "Topik tidak valid atau Anda tidak memiliki akses ke topik tersebut.";
        } elseif ($action === "create") {
            $input = trim((string)($_POST["input"] ?? ""));
            $rawResponses = $_POST["responses"] ?? [];
            if (!is_array($rawResponses)) {
                $rawResponses = [];
            }
            $responses = [];
            foreach ($rawResponses as $rawResponse) {
                $text = trim((string)$rawResponse);
                if ($text !== "") {
                    $responses[] = $text;
                }
            }

            $knowledgeFormInput = $input;
            $knowledgeFormResponses = !empty($responses) ? $responses : [""];

            if ($knowledgeTopicId <= 0) {
                $knowledgeError = "Pilih topik terlebih dahulu.";
            } elseif ($input === "" || mb_strlen($input) > 500) {
                $knowledgeError = "Input wajib diisi (maksimal 500 karakter).";
            } elseif (empty($responses)) {
                $knowledgeError = "Minimal satu response harus diisi.";
            } else {
                $tooLong = false;
                foreach ($responses as $text) {
                    if (mb_strlen($text) > 2000) {
                        $tooLong = true;
                        break;
                    }
                }

                if ($tooLong) {
                    $knowledgeError = "Response maksimal 2000 karakter.";
                } else {
                    try {
                        $pdo->beginTransaction();

                        $stmt = $pdo->prepare("INSERT INTO chat_inputs (topics_id, input) VALUES (:topics_id, :input)");
                        $stmt->execute([
                            ":topics_id" => $knowledgeTopicId,
                            ":input" => $input,
                        ]);
                        $inputId = (int)$pdo->lastInsertId();

                        $insert = $pdo->prepare("INSERT INTO chat_responses (chat_inputs_id, response) VALUES (:input_id, :response)");
                        foreach ($responses as $text) {
                            $insert->execute([
                                ":input_id" => $inputId,
                                ":response" => $text,
                            ]);
                        }

                        $pdo->commit();
                        redirect(app_url("index.php?page=knowledge&topic=" . $knowledgeTopicId . "&msg=created"));
                    } catch (PDOException $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $knowledgeError = "Gagal menyimpan pengetahuan. Silakan coba lagi.";
                    }
                }
            }
        } elseif ($action === "update") {
            $inputId = (int)($_POST["id"] ?? 0);
            $input = trim((string)($_POST["input"] ?? ""));

            $stmt = $pdo->prepare("SELECT id, topics_id, input FROM chat_inputs WHERE id = :id AND topics_id = :topics_id LIMIT 1");
            $stmt->execute([
                ":id" => $inputId,
                ":topics_id" => $knowledgeTopicId,
            ]);
            $knowledgeEditInput = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

            if (!$knowledgeEditInput) {
                $knowledgeError = "Pengetahuan tidak ditemukan pada topik ini.";
            } elseif ($input === "" || mb_strlen($input) > 500) {
                $knowledgeError = "Input wajib diisi (maksimal 500 karakter).";
                $knowledgeEditId = $inputId;
            } else {
                $rawResponses = $_POST["responses"] ?? [];
                if (!is_array($rawResponses)) {
                    $rawResponses = [];
                }
                $rawNew = $_POST["new_responses"] ?? [];
                if (!is_array($rawNew)) {
                    $rawNew = [];
                }
                $deleteIds = $_POST["delete_responses"] ?? [];
                if (!is_array($deleteIds)) {
                    $deleteIds = [];
                }
                $deleteSet = [];
                foreach ($deleteIds as $deleteId) {
                    $deleteSet[(int)$deleteId] = true;
                }

                $stmt = $pdo->prepare("SELECT id FROM chat_responses WHERE chat_inputs_id = :id");
                $stmt->execute([":id" => $inputId]);
                $existingIds = array_map("intval", $stmt->fetchAll(PDO::FETCH_COLUMN));

                $tooLong = false;
                $updates = [];
                foreach ($existingIds as $responseId) {
                    if (isset($deleteSet[$responseId])) {
                        continue;
                    }
                    $text = trim((string)($rawResponses[$responseId] ?? ""));
                    if ($text === "") {
                        $deleteSet[$responseId] = true;
                        continue;
                    }
                    if (mb_strlen($text) > 2000) {
                        $tooLong = true;
                        break;
                    }
                    $updates[$responseId] = $text;
                }

                $newResponses = [];
                if (!$tooLong) {
                    foreach ($rawNew as $rawText) {
                        $text = trim((string)$rawText);
                        if ($text === "") {
                            continue;
                        }
                        if (mb_strlen($text) > 2000) {
                            $tooLong = true;
                            break;
                        }
                        $newResponses[] = $text;
                    }
                }

                $remaining = (count($updates) + count($newResponses));
                if ($tooLong) {
                    $knowledgeError = "Response maksimal 2000 karakter.";
                    $knowledgeEditId = $inputId;
                } elseif ($remaining <= 0) {
                    $knowledgeError = "Minimal satu response harus tetap ada.";
                    $knowledgeEditId = $inputId;
                } else {
                    try {
                        $pdo->beginTransaction();

                        $stmt = $pdo->prepare("UPDATE chat_inputs SET input = :input WHERE id = :id");
                        $stmt->execute([
                            ":input" => $input,
                            ":id" => $inputId,
                        ]);

                        $updateStmt = $pdo->prepare("UPDATE chat_responses SET response = :response WHERE id = :id AND chat_inputs_id = :input_id");
                        foreach ($updates as $responseId => $text) {
                            $updateStmt->execute([
                                ":response" => $text,
                                ":id" => $responseId,
                                ":input_id" => $inputId,
                            ]);
                        }

                        $deleteStmt = $pdo->prepare("DELETE FROM chat_responses WHERE id = :id AND chat_inputs_id = :input_id");
                        foreach (array_keys($deleteSet) as $responseId) {
                            $deleteStmt->execute([
                                ":id" => $responseId,
                                ":input_id" => $inputId,
                            ]);
                        }

                        if (!empty($newResponses)) {
                            $insert = $pdo->prepare("INSERT INTO chat_responses (chat_inputs_id, response) VALUES (:input_id, :response)");
                            foreach ($newResponses as $text) {
                                $insert->execute([
                                    ":input_id" => $inputId,
                                    ":response" => $text,
                                ]);
                            }
                        }

                        $pdo->commit();
                        redirect(app_url("index.php?page=knowledge&topic=" . $knowledgeTopicId . "&msg=updated"));
                    } catch (PDOException $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $knowledgeError = "Gagal memperbarui pengetahuan. Silakan coba lagi.";
                        $knowledgeEditId = $inputId;
                    }
                }
            }
        } elseif ($action === "delete") {
            $inputId = (int)($_POST["id"] ?? 0);

            $stmt = $pdo->prepare("SELECT id FROM chat_inputs WHERE id = :id AND topics_id = :topics_id LIMIT 1");
            $stmt->execute([
                ":id" => $inputId,
                ":topics_id" => $knowledgeTopicId,
            ]);

            if (!$stmt->fetchColumn()) {
                $knowledgeError = "Pengetahuan tidak ditemukan pada topik ini.";
            } else {
                try {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("DELETE FROM chat_responses WHERE chat_inputs_id = :id");
                    $stmt->execute([":id" => $inputId]);
                    $stmt = $pdo->prepare("DELETE FROM chat_inputs WHERE id = :id");
                    $stmt->execute([":id" => $inputId]);
                    $pdo->commit();
                    redirect(app_url("index.php?page=knowledge&topic=" . $knowledgeTopicId . "&msg=deleted"));
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $knowledgeError = "Gagal menghapus pengetahuan. Silakan coba lagi.";
                }
            }
        } else {
            $knowledgeError = "Aksi tidak dikenal.";
        }
    }

    if ($knowledgeEditId > 0) {
        $stmt = $pdo->prepare("SELECT id, topics_id, input FROM chat_inputs WHERE id = :id AND topics_id = :topics_id LIMIT 1");
        $stmt->execute([
            ":id" => $knowledgeEditId,
            ":topics_id" => $knowledgeTopicId,
        ]);
        $knowledgeEditInput = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if (!$knowledgeEditInput) {
            $knowledgeError = $knowledgeError !== "" ? $knowledgeError : "Pengetahuan tidak ditemukan pada topik ini.";
            $knowledgeEditId = 0;
        } else {
            $stmt = $pdo->prepare("SELECT id, response FROM chat_responses WHERE chat_inputs_id = :id ORDER BY id ASC");
            $stmt->execute([":id" => $knowledgeEditId]);
            $knowledgeEditResponses = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    if ($knowledgeTopicId > 0) {
        $sql = "SELECT ci.id AS input_id, ci.input, r.id AS response_id, r.response
                FROM chat_inputs ci
                LEFT JOIN chat_responses r ON r.chat_inputs_id = ci.id
                WHERE ci.topics_id = :tid";
        $params = [":tid" => $knowledgeTopicId];
        if ($knowledgeSearch !== "") {
            $sql .= " AND LOWER(ci.input) LIKE :q";
            $params[":q"] = "%" . strtolower($knowledgeSearch) . "%";
        }
        $sql .= " ORDER BY ci.input ASC, ci.id ASC, r.id ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $inputId = (int)$row["input_id"];
            if (!isset($knowledgeInputs[$inputId])) {
                $knowledgeInputs[$inputId] = [
                    "id" => $inputId,
                    "input" => (string)$row["input"],
                    "responses" => [],
                ];
            }
            if ($row["response_id"] !== null) {
                $knowledgeInputs[$inputId]["responses"][] = [
                    "id" => (int)$row["response_id"],
                    "response" => (string)$row["response"],
                ];
            }
        }
        $knowledgeInputs = array_values($knowledgeInputs);
    }
}

function dashboard_stats(PDO $pdo, array $user): array {
    if (has_role($user, ["adm"])) {
        return [
            ["label" => "User (usr)", "value" => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'usr'")->fetchColumn(), "icon" => "◉"],
            ["label" => "Topik", "value" => (int)$pdo->query("SELECT COUNT(*) FROM topics")->fetchColumn(), "icon" => "▤"],
            ["label" => "Input Pengetahuan", "value" => (int)$pdo->query("SELECT COUNT(*) FROM chat_inputs")->fetchColumn(), "icon" => "◫"],
            ["label" => "Klien API", "value" => (int)$pdo->query("SELECT COUNT(*) FROM clients")->fetchColumn(), "icon" => "⬡"],
        ];
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM manages WHERE users_id = :id");
    $stmt->execute([":id" => $user["id"]]);
    $topics = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT ci.id) FROM chat_inputs ci JOIN manages m ON m.topics_id = ci.topics_id WHERE m.users_id = :id");
    $stmt->execute([":id" => $user["id"]]);
    $inputs = (int)$stmt->fetchColumn();

    return [
        ["label" => "Topik Diizinkan", "value" => $topics, "icon" => "▤"],
        ["label" => "Input Pengetahuan", "value" => $inputs, "icon" => "◫"],
    ];
}

$stats = $user ? dashboard_stats($pdo, $user) : [];
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <base href="<?php echo h(app_base_url()); ?>">
    <title>Dashboard SDRBot</title>
    <link rel="stylesheet" href="../ast/style.css">
    <link rel="stylesheet" href="dashboard.css">
</head>
<body class="dashboard-body">
<?php if (!$user): ?>
    <div class="login-wrap">
        <div class="login-card panel">
            <div class="login-brand">
                <img src="../ast/logo-sudira.png" alt="Logo Sudira" width="56" height="56" decoding="async">
                <div>
                    <h1>SDRBot Dashboard</h1>
                    <p>Chatbot Sumbawa Digital Ranch</p>
                </div>
            </div>

            <div class="login-body">
                <h2>Masuk</h2>
                <p class="hint">Gunakan akun administrator atau akun ahli yang sudah terdaftar.</p>

                <?php if ($error !== ""): ?>
                    <div class="alert error"><?php echo h($error); ?></div>
                <?php endif; ?>

                <form method="post" action="<?php echo h(app_url("index.php")); ?>" class="login-form">
                    <label>
                        <span>Email</span>
                        <input type="email" name="email" required autocomplete="username" placeholder="nama@email.com" value="<?php echo h((string)($_POST["email"] ?? "")); ?>">
                    </label>
                    <label>
                        <span>Password</span>
                        <input type="password" name="password" required autocomplete="current-password" placeholder="••••••••">
                    </label>
                    <button type="submit" class="login-btn">Masuk</button>
                </form>
            </div>
        </div>
        <p class="login-foot">Halaman ini hanya untuk pengelola chatbot.</p>
    </div>
<?php else: ?>
    <div class="dash-layout">
        <aside class="sidebar">
            <div class="sidebar-brand">
                <img src="../ast/logo-sudira.png" alt="Logo Sudira" width="44" height="44" decoding="async">
                <div>
                    <strong>SDRBot</strong>
                    <span>Dashboard</span>
                </div>
            </div>

            <nav class="side-nav" aria-label="Navigasi dashboard">
                <?php foreach ($pages as $key => $item): ?>
                    <?php if (!has_role($user, $item["roles"])) continue; ?>
                    <a href="index.php?page=<?php echo h($key); ?>" class="<?php echo $key === $page ? "active" : ""; ?>">
                        <span class="nav-icon" aria-hidden="true"><?php echo h($item["icon"]); ?></span>
                        <span><?php echo h($item["label"]); ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="sidebar-foot">
                <a href="../index.php">← Ke Chat</a>
                <a href="logout.php">Keluar</a>
            </div>
        </aside>

        <div class="dash-main">
            <header class="topbar">
                <div>
                    <h1><?php echo h($currentPage["title"]); ?></h1>
                    <p><?php echo h($currentPage["desc"]); ?></p>
                </div>
                <div class="user-chip">
                    <div class="avatar" aria-hidden="true"><?php echo h(strtoupper(substr($user["name"], 0, 1))); ?></div>
                    <div>
                        <strong><?php echo h($user["real_name"]); ?></strong>
                        <span><?php echo h(role_label($user["role"])); ?></span>
                    </div>
                </div>
            </header>

            <main class="dash-content">
                <?php if (!$allowed): ?>
                    <section class="panel content-card">
                        <div class="empty-state">
                            <h2>Akses ditolak</h2>
                            <p>Role Anda tidak diizinkan membuka halaman ini.</p>
                            <a class="button-link" href="index.php?page=dashboard">Kembali ke Dashboard</a>
                        </div>
                    </section>
                <?php elseif ($page === "dashboard"): ?>
                    <section class="stats-grid">
                        <?php foreach ($stats as $stat): ?>
                            <div class="panel stat-card">
                                <div class="stat-icon" aria-hidden="true"><?php echo h($stat["icon"]); ?></div>
                                <div class="stat-value"><?php echo (int)$stat["value"]; ?></div>
                                <div class="stat-label"><?php echo h($stat["label"]); ?></div>
                            </div>
                        <?php endforeach; ?>
                    </section>

                    <section class="panel content-card">
                        <div class="card-head">
                            <h2>Menu Cepat</h2>
                            <p>Pilih salah satu menu untuk mulai mengelola chatbot.</p>
                        </div>
                        <div class="quick-grid">
                            <?php foreach ($pages as $key => $item): ?>
                                <?php if ($key === "dashboard" || !has_role($user, $item["roles"])) continue; ?>
                                <a class="quick-card" href="index.php?page=<?php echo h($key); ?>">
                                    <span class="nav-icon" aria-hidden="true"><?php echo h($item["icon"]); ?></span>
                                    <div>
                                        <strong><?php echo h($item["label"]); ?></strong>
                                        <span><?php echo h($item["title"]); ?></span>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php elseif ($page === "users"): ?>
                    <section class="panel content-card">
                        <div class="card-head">
                            <h2>Daftar User Ahli</h2>
                            <p>Kelola akun dengan role <strong>usr</strong> (ahli). Akun administrator tidak ditampilkan di sini.</p>
                        </div>

                        <?php if ($userNotice !== ""): ?>
                            <div class="alert success content-alert"><?php echo h($userNotice); ?></div>
                        <?php endif; ?>

                        <?php if ($userError !== ""): ?>
                            <div class="alert error content-alert"><?php echo h($userError); ?></div>
                        <?php endif; ?>

                        <div class="user-layout">
                            <div class="user-form-panel">
                                <h3><?php echo $editMode ? "Edit User" : "Tambah User"; ?></h3>
                                <p class="hint"><?php echo $editMode ? "Kosongkan password jika tidak ingin mengubahnya." : "User baru akan dibuat dengan role usr."; ?></p>

                                <form method="post" action="<?php echo h(app_url("index.php?page=users")); ?>" class="admin-form">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="action" value="<?php echo $editMode ? "update" : "create"; ?>">
                                    <input type="hidden" name="id" value="<?php echo (int)$userForm["id"]; ?>">

                                    <label class="field">
                                        <span>Nama User</span>
                                        <input type="text" name="name" maxlength="50" required value="<?php echo h($userForm["name"]); ?>" placeholder="mis. budi.sapi">
                                    </label>

                                    <label class="field">
                                        <span>Nama Lengkap</span>
                                        <input type="text" name="real_name" maxlength="100" required value="<?php echo h($userForm["real_name"]); ?>" placeholder="mis. Budi Santoso">
                                    </label>

                                    <label class="field">
                                        <span>Email</span>
                                        <input type="email" name="email" maxlength="50" required value="<?php echo h($userForm["email"]); ?>" placeholder="nama@email.com">
                                    </label>

                                    <label class="field">
                                        <span>Password <?php echo $editMode ? "(opsional)" : ""; ?></span>
                                        <input type="password" name="password" minlength="8" <?php echo $editMode ? "" : "required"; ?> autocomplete="new-password" placeholder="<?php echo $editMode ? "Kosongkan jika tidak diubah" : "Minimal 8 karakter"; ?>">
                                    </label>

                                    <label class="field">
                                        <span>Role</span>
                                        <input type="text" value="Ahli (usr)" disabled>
                                    </label>

                                    <div class="form-actions">
                                        <button type="submit"><?php echo $editMode ? "Simpan Perubahan" : "Tambah User"; ?></button>
                                        <?php if ($editMode): ?>
                                            <a class="button-link secondary" href="index.php?page=users">Batal</a>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </div>

                            <div class="user-list-panel">
                                <form method="get" action="<?php echo h(app_url("index.php")); ?>" class="list-toolbar">
                                    <input type="hidden" name="page" value="users">
                                    <input type="search" name="q" value="<?php echo h($userSearch); ?>" placeholder="Cari nama atau email...">
                                    <button type="submit" class="secondary">Cari</button>
                                    <?php if ($userSearch !== ""): ?>
                                        <a class="toolbar-link" href="index.php?page=users">Reset</a>
                                    <?php endif; ?>
                                    <span class="count-badge"><?php echo count($userList); ?> user</span>
                                </form>

                                <?php if (empty($userList)): ?>
                                    <div class="empty-list">
                                        <strong>Belum ada user ahli.</strong>
                                        <span><?php echo $userSearch !== "" ? "Tidak ada hasil untuk pencarian tersebut." : "Tambahkan user melalui form di samping."; ?></span>
                                    </div>
                                <?php else: ?>
                                    <div class="table-wrap">
                                        <table class="data-table">
                                            <thead>
                                                <tr>
                                                    <th>Nama</th>
                                                    <th>Nama Lengkap</th>
                                                    <th>Email</th>
                                                    <th>Dibuat</th>
                                                    <th class="actions-col">Aksi</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($userList as $row): ?>
                                                    <tr>
                                                        <td><strong><?php echo h((string)$row["name"]); ?></strong></td>
                                                        <td><?php echo h((string)$row["real_name"]); ?></td>
                                                        <td><?php echo h((string)$row["email"]); ?></td>
                                                        <td><?php echo !empty($row["created_at"]) ? h(date("d/m/Y H:i", strtotime((string)$row["created_at"]))) : "-"; ?></td>
                                                        <td>
                                                            <div class="row-actions">
                                                                <a class="action-link" href="index.php?page=users&amp;edit=<?php echo (int)$row["id"]; ?>">Edit</a>
                                                                <form method="post" action="<?php echo h(app_url("index.php?page=users")); ?>" class="inline-form" onsubmit="return confirm('Hapus user ini?');">
                                                                    <?php echo csrf_field(); ?>
                                                                    <input type="hidden" name="action" value="delete">
                                                                    <input type="hidden" name="id" value="<?php echo (int)$row["id"]; ?>">
                                                                    <button type="submit" class="link-danger">Hapus</button>
                                                                </form>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>
                <?php elseif ($page === "topics"): ?>
                    <section class="panel content-card">
                        <div class="card-head">
                            <h2>Daftar Topik</h2>
                            <p>Kelola topik percakapan chatbot. Topik <strong>umum</strong> adalah topik default dan dilindungi dari perubahan nama/penghapusan.</p>
                        </div>

                        <?php if ($topicNotice !== ""): ?>
                            <div class="alert success content-alert"><?php echo h($topicNotice); ?></div>
                        <?php endif; ?>

                        <?php if ($topicError !== ""): ?>
                            <div class="alert error content-alert"><?php echo h($topicError); ?></div>
                        <?php endif; ?>

                        <?php $topicIsDefault = $topicEditMode && strtolower((string)$topicForm["topic"]) === "umum"; ?>

                        <div class="user-layout">
                            <div class="user-form-panel">
                                <h3><?php echo $topicEditMode ? "Edit Topik" : "Tambah Topik"; ?></h3>
                                <p class="hint"><?php echo $topicEditMode ? "Perbarui nama atau deskripsi topik." : "Buat topik baru untuk mengelompokkan pengetahuan chatbot."; ?></p>

                                <form method="post" action="<?php echo h(app_url("index.php?page=topics")); ?>" class="admin-form">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="action" value="<?php echo $topicEditMode ? "update" : "create"; ?>">
                                    <input type="hidden" name="id" value="<?php echo (int)$topicForm["id"]; ?>">

                                    <label class="field">
                                        <span>Nama Topik</span>
                                        <input type="text" name="topic" maxlength="15" required value="<?php echo h($topicForm["topic"]); ?>" placeholder="mis. kesehatan" <?php echo $topicIsDefault ? "readonly" : ""; ?>>
                                        <?php if ($topicIsDefault): ?>
                                            <small class="field-note">Nama topik default tidak dapat diubah.</small>
                                        <?php endif; ?>
                                    </label>

                                    <label class="field">
                                        <span>Deskripsi</span>
                                        <textarea name="description" rows="4" maxlength="500" placeholder="Deskripsi singkat topik (opsional)"><?php echo h($topicForm["description"]); ?></textarea>
                                    </label>

                                    <div class="form-actions">
                                        <button type="submit"><?php echo $topicEditMode ? "Simpan Perubahan" : "Tambah Topik"; ?></button>
                                        <?php if ($topicEditMode): ?>
                                            <a class="button-link secondary" href="index.php?page=topics">Batal</a>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </div>

                            <div class="user-list-panel">
                                <form method="get" action="<?php echo h(app_url("index.php")); ?>" class="list-toolbar">
                                    <input type="hidden" name="page" value="topics">
                                    <input type="search" name="q" value="<?php echo h($topicSearch); ?>" placeholder="Cari topik atau deskripsi...">
                                    <button type="submit" class="secondary">Cari</button>
                                    <?php if ($topicSearch !== ""): ?>
                                        <a class="toolbar-link" href="index.php?page=topics">Reset</a>
                                    <?php endif; ?>
                                    <span class="count-badge"><?php echo count($topicList); ?> topik</span>
                                </form>

                                <?php if (empty($topicList)): ?>
                                    <div class="empty-list">
                                        <strong>Belum ada topik.</strong>
                                        <span><?php echo $topicSearch !== "" ? "Tidak ada hasil untuk pencarian tersebut." : "Tambahkan topik melalui form di samping."; ?></span>
                                    </div>
                                <?php else: ?>
                                    <div class="table-wrap">
                                        <table class="data-table">
                                            <thead>
                                                <tr>
                                                    <th>Topik</th>
                                                    <th>Deskripsi</th>
                                                    <th>Pengetahuan</th>
                                                    <th>Dibuat</th>
                                                    <th class="actions-col">Aksi</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($topicList as $row): ?>
                                                    <?php
                                                    $rowIsDefault = strtolower((string)$row["topic"]) === "umum";
                                                    $canDelete = !$rowIsDefault && (int)$row["input_count"] === 0;
                                                    ?>
                                                    <tr>
                                                        <td><strong><?php echo h((string)$row["topic"]); ?></strong></td>
                                                        <td class="desc-cell"><?php echo !empty($row["description"]) ? h((string)$row["description"]) : "-"; ?></td>
                                                        <td><span class="count-pill"><?php echo (int)$row["input_count"]; ?> input</span></td>
                                                        <td><?php echo !empty($row["created_at"]) ? h(date("d/m/Y H:i", strtotime((string)$row["created_at"]))) : "-"; ?></td>
                                                        <td>
                                                            <div class="row-actions">
                                                                <a class="action-link" href="index.php?page=topics&amp;edit=<?php echo (int)$row["id"]; ?>">Edit</a>
                                                                <?php if ($canDelete): ?>
                                                                    <form method="post" action="<?php echo h(app_url("index.php?page=topics")); ?>" class="inline-form" onsubmit="return confirm('Hapus topik ini?');">
                                                                        <?php echo csrf_field(); ?>
                                                                        <input type="hidden" name="action" value="delete">
                                                                        <input type="hidden" name="id" value="<?php echo (int)$row["id"]; ?>">
                                                                        <button type="submit" class="link-danger">Hapus</button>
                                                                    </form>
                                                                <?php else: ?>
                                                                    <span class="link-disabled" title="<?php echo $rowIsDefault ? "Topik default tidak dapat dihapus" : "Topik masih memiliki pengetahuan"; ?>">Hapus</span>
                                                                <?php endif; ?>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>
                <?php elseif ($page === "experts"): ?>
                    <section class="panel content-card">
                        <div class="card-head">
                            <h2>Hak Akses Ahli</h2>
                            <p>Pilih user ahli (role <strong>usr</strong>) di samping, lalu tentukan topik yang boleh dikelolanya.</p>
                        </div>

                        <?php if ($expertNotice !== ""): ?>
                            <div class="alert success content-alert"><?php echo h($expertNotice); ?></div>
                        <?php endif; ?>

                        <?php if ($expertError !== ""): ?>
                            <div class="alert error content-alert"><?php echo h($expertError); ?></div>
                        <?php endif; ?>

                        <div class="expert-layout">
                            <div class="expert-list-panel">
                                <div class="panel-subhead">
                                    <span>Daftar Ahli</span>
                                    <span class="count-badge"><?php echo count($expertList); ?> ahli</span>
                                </div>

                                <?php if (empty($expertList)): ?>
                                    <div class="empty-list">
                                        <strong>Belum ada user ahli.</strong>
                                        <span>Tambahkan user bertipe usr melalui menu User terlebih dahulu.</span>
                                    </div>
                                <?php else: ?>
                                    <nav class="expert-list" aria-label="Daftar ahli">
                                        <?php foreach ($expertList as $expert): ?>
                                            <a href="index.php?page=experts&amp;user=<?php echo (int)$expert["id"]; ?>" class="expert-item <?php echo (int)$expert["id"] === $selectedExpertId ? "active" : ""; ?>">
                                                <span class="expert-avatar" aria-hidden="true"><?php echo h(strtoupper(substr((string)$expert["real_name"] !== "" ? (string)$expert["real_name"] : (string)$expert["name"], 0, 1))); ?></span>
                                                <span class="expert-meta">
                                                    <strong><?php echo h((string)$expert["real_name"]); ?></strong>
                                                    <span><?php echo h((string)$expert["name"]); ?> &middot; <?php echo h((string)$expert["email"]); ?></span>
                                                </span>
                                                <span class="count-pill"><?php echo (int)$expert["topic_count"]; ?> topik</span>
                                            </a>
                                        <?php endforeach; ?>
                                    </nav>
                                <?php endif; ?>
                            </div>

                            <div class="expert-detail-panel">
                                <?php if (!$selectedExpert): ?>
                                    <div class="empty-list expert-empty">
                                        <strong>Belum ada ahli dipilih.</strong>
                                        <span>Pilih salah satu ahli pada daftar di samping untuk mengatur hak akses topik.</span>
                                    </div>
                                <?php else: ?>
                                    <div class="expert-detail-head">
                                        <div>
                                            <h3><?php echo h((string)$selectedExpert["real_name"]); ?></h3>
                                            <p class="hint"><?php echo h((string)$selectedExpert["name"]); ?> &middot; <?php echo h((string)$selectedExpert["email"]); ?></p>
                                        </div>
                                        <span class="count-pill"><?php echo count($expertSelection); ?> topik dipilih</span>
                                    </div>

                                    <?php if (empty($expertTopics)): ?>
                                        <div class="empty-list">
                                            <strong>Belum ada topik.</strong>
                                            <span>Tambahkan topik terlebih dahulu melalui menu Topik.</span>
                                        </div>
                                    <?php else: ?>
                                        <form method="post" action="<?php echo h(app_url("index.php?page=experts&user=" . (int)$selectedExpert["id"])); ?>" class="admin-form" id="expert-access-form">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="save">
                                            <input type="hidden" name="user_id" value="<?php echo (int)$selectedExpert["id"]; ?>">

                                            <div class="expert-tools">
                                                <span class="hint">Centang topik yang boleh dikelola ahli ini.</span>
                                                <div class="tool-buttons">
                                                    <button type="button" class="secondary small" onclick="document.querySelectorAll('#expert-access-form .topic-check input').forEach(function (el) { el.checked = true; });">Pilih semua</button>
                                                    <button type="button" class="secondary small" onclick="document.querySelectorAll('#expert-access-form .topic-check input').forEach(function (el) { el.checked = false; });">Kosongkan</button>
                                                </div>
                                            </div>

                                            <div class="topic-check-grid">
                                                <?php foreach ($expertTopics as $topic): ?>
                                                    <label class="topic-check">
                                                        <input type="checkbox" name="topics[]" value="<?php echo (int)$topic["id"]; ?>" <?php echo isset($expertSelection[(int)$topic["id"]]) ? "checked" : ""; ?>>
                                                        <span class="topic-check-body">
                                                            <strong><?php echo h((string)$topic["topic"]); ?></strong>
                                                            <span><?php echo !empty($topic["description"]) ? h((string)$topic["description"]) : "Tanpa deskripsi"; ?></span>
                                                        </span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>

                                            <div class="form-actions">
                                                <button type="submit">Simpan Hak Akses</button>
                                                <a class="button-link secondary" href="index.php?page=experts">Batal</a>
                                            </div>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>
                <?php elseif ($page === "clients"): ?>
                    <section class="panel content-card">
                        <div class="card-head">
                            <h2>Daftar Klien API</h2>
                            <p>Kelola klien pengakses API. API key dibuat otomatis, dan hanya klien <strong>aktif</strong> yang boleh mengakses API.</p>
                        </div>

                        <?php if ($clientNotice !== ""): ?>
                            <div class="alert success content-alert"><?php echo h($clientNotice); ?></div>
                        <?php endif; ?>

                        <?php if ($clientError !== ""): ?>
                            <div class="alert error content-alert"><?php echo h($clientError); ?></div>
                        <?php endif; ?>

                        <div class="user-layout">
                            <div class="user-form-panel">
                                <h3><?php echo $clientEditMode ? "Edit Klien" : "Tambah Klien"; ?></h3>
                                <p class="hint"><?php echo $clientEditMode ? "Perbarui data klien atau buat ulang API key." : "API key akan dibuat otomatis setelah klien disimpan."; ?></p>

                                <form method="post" action="<?php echo h(app_url("index.php?page=clients")); ?>" class="admin-form">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="action" value="<?php echo $clientEditMode ? "update" : "create"; ?>">
                                    <input type="hidden" name="id" value="<?php echo (int)$clientForm["id"]; ?>">

                                    <label class="field">
                                        <span>Nama Klien</span>
                                        <input type="text" name="name" maxlength="100" required value="<?php echo h($clientForm["name"]); ?>" placeholder="mis. yipsip">
                                    </label>

                                    <label class="field">
                                        <span>Email</span>
                                        <input type="email" name="email" maxlength="50" required value="<?php echo h($clientForm["email"]); ?>" placeholder="nama@email.com">
                                    </label>

                                    <?php if ($clientEditMode && $clientForm["api_key"] !== ""): ?>
                                        <label class="field">
                                            <span>API Key Saat Ini</span>
                                            <input type="text" value="<?php echo h($clientForm["api_key"]); ?>" readonly onclick="this.select();">
                                            <small class="field-note">Klik untuk memilih seluruh key, lalu salin.</small>
                                        </label>
                                    <?php endif; ?>

                                    <label class="checkbox-field">
                                        <input type="checkbox" name="active" value="1" <?php echo (int)$clientForm["active"] === 1 ? "checked" : ""; ?>>
                                        <span>Klien aktif (diizinkan mengakses API)</span>
                                    </label>

                                    <?php if ($clientEditMode): ?>
                                        <label class="checkbox-field">
                                            <input type="checkbox" name="regenerate_key" value="1">
                                            <span>Buat ulang API key (key lama tidak berlaku)</span>
                                        </label>
                                    <?php endif; ?>

                                    <div class="form-actions">
                                        <button type="submit"><?php echo $clientEditMode ? "Simpan Perubahan" : "Tambah Klien"; ?></button>
                                        <?php if ($clientEditMode): ?>
                                            <a class="button-link secondary" href="index.php?page=clients">Batal</a>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </div>

                            <div class="user-list-panel">
                                <form method="get" action="<?php echo h(app_url("index.php")); ?>" class="list-toolbar">
                                    <input type="hidden" name="page" value="clients">
                                    <input type="search" name="q" value="<?php echo h($clientSearch); ?>" placeholder="Cari nama atau email...">
                                    <button type="submit" class="secondary">Cari</button>
                                    <?php if ($clientSearch !== ""): ?>
                                        <a class="toolbar-link" href="index.php?page=clients">Reset</a>
                                    <?php endif; ?>
                                    <span class="count-badge"><?php echo count($clientList); ?> klien</span>
                                </form>

                                <?php if (empty($clientList)): ?>
                                    <div class="empty-list">
                                        <strong>Belum ada klien.</strong>
                                        <span><?php echo $clientSearch !== "" ? "Tidak ada hasil untuk pencarian tersebut." : "Tambahkan klien melalui form di samping."; ?></span>
                                    </div>
                                <?php else: ?>
                                    <div class="table-wrap">
                                        <table class="data-table">
                                            <thead>
                                                <tr>
                                                    <th>Nama</th>
                                                    <th>Email</th>
                                                    <th>API Key</th>
                                                    <th>Status</th>
                                                    <th>Hit</th>
                                                    <th>Dibuat</th>
                                                    <th class="actions-col">Aksi</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($clientList as $row): ?>
                                                    <?php
                                                    $apiKey = (string)$row["api_key"];
                                                    $apiKeyShort = strlen($apiKey) > 22 ? substr($apiKey, 0, 10) . "…" . substr($apiKey, -6) : $apiKey;
                                                    $isActive = (int)$row["active"] === 1;
                                                    ?>
                                                    <tr>
                                                        <td><strong><?php echo h((string)$row["name"]); ?></strong></td>
                                                        <td><?php echo h((string)$row["email"]); ?></td>
                                                        <td>
                                                            <div class="api-key-cell">
                                                                <code class="api-key" title="<?php echo h($apiKey); ?>"><?php echo h($apiKeyShort); ?></code>
                                                                <button type="button" class="link-copy" onclick="var b=this;navigator.clipboard.writeText('<?php echo h($apiKey); ?>').then(function(){b.textContent='Tersalin';setTimeout(function(){b.textContent='Salin';},1200);});">Salin</button>
                                                            </div>
                                                        </td>
                                                        <td>
                                                            <span class="status-pill <?php echo $isActive ? "on" : "off"; ?>"><?php echo $isActive ? "Aktif" : "Nonaktif"; ?></span>
                                                        </td>
                                                        <td><span class="hit-count"><?php echo (int)$row["hit"]; ?></span></td>
                                                        <td><?php echo !empty($row["created_at"]) ? h(date("d/m/Y H:i", strtotime((string)$row["created_at"]))) : "-"; ?></td>
                                                        <td>
                                                            <div class="row-actions">
                                                                <a class="action-link" href="index.php?page=clients&amp;edit=<?php echo (int)$row["id"]; ?>">Edit</a>
                                                                <form method="post" action="<?php echo h(app_url("index.php?page=clients")); ?>" class="inline-form" onsubmit="return confirm('Hapus klien ini? API key-nya tidak akan bisa dipakai lagi.');">
                                                                    <?php echo csrf_field(); ?>
                                                                    <input type="hidden" name="action" value="delete">
                                                                    <input type="hidden" name="id" value="<?php echo (int)$row["id"]; ?>">
                                                                    <button type="submit" class="link-danger">Hapus</button>
                                                                </form>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>
                <?php elseif ($page === "knowledge"): ?>
                    <section class="panel content-card">
                        <div class="card-head">
                            <h2>Pengetahuan Chatbot</h2>
                            <p>Kelola pasangan input–response per topik. Satu input boleh memiliki banyak response.</p>
                        </div>

                        <?php if ($knowledgeNotice !== ""): ?>
                            <div class="alert success content-alert"><?php echo h($knowledgeNotice); ?></div>
                        <?php endif; ?>

                        <?php if ($knowledgeError !== ""): ?>
                            <div class="alert error content-alert"><?php echo h($knowledgeError); ?></div>
                        <?php endif; ?>

                        <?php if (empty($knowledgeTopics)): ?>
                            <div class="empty-list knowledge-empty">
                                <strong>Belum ada topik yang bisa dikelola.</strong>
                                <span><?php echo has_role($user, ["adm"]) ? "Tambahkan topik terlebih dahulu melalui menu Topik." : "Minta administrator memberikan hak akses topik kepada Anda melalui menu Ahli."; ?></span>
                            </div>
                        <?php else: ?>
                            <?php
                            $knowledgeTotalResponses = 0;
                            foreach ($knowledgeInputs as $knowledgeItem) {
                                $knowledgeTotalResponses += count($knowledgeItem["responses"]);
                            }
                            $knowledgeIsEdit = $knowledgeEditInput !== null;
                            ?>

                            <div class="knowledge-toolbar">
                                <form method="get" action="<?php echo h(app_url("index.php")); ?>" class="list-toolbar">
                                    <input type="hidden" name="page" value="knowledge">
                                    <label class="inline-field">
                                        <span>Topik</span>
                                        <select name="topic" onchange="this.form.submit()">
                                            <?php foreach ($knowledgeTopics as $topicRow): ?>
                                                <option value="<?php echo (int)$topicRow["id"]; ?>" <?php echo (int)$topicRow["id"] === $knowledgeTopicId ? "selected" : ""; ?>><?php echo h((string)$topicRow["topic"]); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <input type="search" name="q" value="<?php echo h($knowledgeSearch); ?>" placeholder="Cari input...">
                                    <button type="submit" class="secondary">Cari</button>
                                    <?php if ($knowledgeSearch !== ""): ?>
                                        <a class="toolbar-link" href="index.php?page=knowledge&amp;topic=<?php echo (int)$knowledgeTopicId; ?>">Reset</a>
                                    <?php endif; ?>
                                    <span class="count-badge"><?php echo count($knowledgeInputs); ?> input &middot; <?php echo $knowledgeTotalResponses; ?> response</span>
                                </form>
                            </div>

                            <div class="knowledge-layout">
                                <div class="user-form-panel">
                                    <h3><?php echo $knowledgeIsEdit ? "Edit Pengetahuan" : "Tambah Pengetahuan"; ?></h3>
                                    <p class="hint"><?php echo $knowledgeIsEdit ? "Ubah input, perbarui response, atau tambah response baru." : "Isi input dan minimal satu response. Response bisa ditambah lebih dari satu."; ?></p>

                                    <form method="post" action="<?php echo h(app_url("index.php?page=knowledge&topic=" . $knowledgeTopicId)); ?>" class="admin-form">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="action" value="<?php echo $knowledgeIsEdit ? "update" : "create"; ?>">
                                        <input type="hidden" name="topics_id" value="<?php echo (int)$knowledgeTopicId; ?>">
                                        <?php if ($knowledgeIsEdit): ?>
                                            <input type="hidden" name="id" value="<?php echo (int)$knowledgeEditInput["id"]; ?>">
                                        <?php endif; ?>

                                        <label class="field">
                                            <span>Input</span>
                                            <textarea name="input" rows="2" maxlength="500" required placeholder="mis. apa kabar"><?php echo h($knowledgeIsEdit ? (string)$knowledgeEditInput["input"] : $knowledgeFormInput); ?></textarea>
                                        </label>

                                        <div class="responses-editor">
                                            <div class="responses-editor-head">
                                                <span>Response</span>
                                                <span class="hint">minimal 1</span>
                                            </div>

                                            <?php if ($knowledgeIsEdit): ?>
                                                <div id="existingResponses">
                                                    <?php foreach ($knowledgeEditResponses as $responseRow): ?>
                                                        <div class="resp-row">
                                                            <textarea name="responses[<?php echo (int)$responseRow["id"]; ?>]" rows="2" maxlength="2000" placeholder="Tulis response..."><?php echo h((string)$responseRow["response"]); ?></textarea>
                                                            <label class="resp-delete">
                                                                <input type="checkbox" name="delete_responses[]" value="<?php echo (int)$responseRow["id"]; ?>">
                                                                <span>Hapus</span>
                                                            </label>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php else: ?>
                                                <div id="existingResponses">
                                                    <?php foreach ($knowledgeFormResponses as $responseText): ?>
                                                        <div class="resp-row">
                                                            <textarea name="responses[]" rows="2" maxlength="2000" placeholder="Tulis response..."><?php echo h((string)$responseText); ?></textarea>
                                                            <button type="button" class="link-danger" onclick="this.parentNode.remove();">Hapus</button>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>

                                            <div id="newRespWrap"></div>

                                            <button type="button" class="secondary small add-resp-btn" onclick="sdrAddResponse('newRespWrap', '<?php echo $knowledgeIsEdit ? "new_responses[]" : "responses[]"; ?>');">+ Tambah Response</button>
                                        </div>

                                        <div class="form-actions">
                                            <button type="submit"><?php echo $knowledgeIsEdit ? "Simpan Perubahan" : "Tambah Pengetahuan"; ?></button>
                                            <?php if ($knowledgeIsEdit): ?>
                                                <a class="button-link secondary" href="index.php?page=knowledge&amp;topic=<?php echo (int)$knowledgeTopicId; ?>">Batal</a>
                                            <?php endif; ?>
                                        </div>
                                    </form>
                                </div>

                                <div class="user-list-panel">
                                    <?php if (empty($knowledgeInputs)): ?>
                                        <div class="empty-list">
                                            <strong>Belum ada pengetahuan pada topik ini.</strong>
                                            <span><?php echo $knowledgeSearch !== "" ? "Tidak ada hasil untuk pencarian tersebut." : "Tambahkan input–response melalui form di samping."; ?></span>
                                        </div>
                                    <?php else: ?>
                                        <div class="knowledge-list">
                                            <?php foreach ($knowledgeInputs as $knowledgeItem): ?>
                                                <?php $isEditingItem = $knowledgeIsEdit && (int)$knowledgeEditInput["id"] === (int)$knowledgeItem["id"]; ?>
                                                <div class="knowledge-item <?php echo $isEditingItem ? "editing" : ""; ?>">
                                                    <div class="knowledge-item-head">
                                                        <div class="knowledge-input-text"><?php echo h($knowledgeItem["input"]); ?></div>
                                                        <div class="row-actions">
                                                            <a class="action-link" href="index.php?page=knowledge&amp;topic=<?php echo (int)$knowledgeTopicId; ?>&amp;edit=<?php echo (int)$knowledgeItem["id"]; ?>">Edit</a>
                                                            <form method="post" action="<?php echo h(app_url("index.php?page=knowledge&topic=" . $knowledgeTopicId)); ?>" class="inline-form" onsubmit="return confirm('Hapus input beserta semua response-nya?');">
                                                                <?php echo csrf_field(); ?>
                                                                <input type="hidden" name="action" value="delete">
                                                                <input type="hidden" name="topics_id" value="<?php echo (int)$knowledgeTopicId; ?>">
                                                                <input type="hidden" name="id" value="<?php echo (int)$knowledgeItem["id"]; ?>">
                                                                <button type="submit" class="link-danger">Hapus</button>
                                                            </form>
                                                        </div>
                                                    </div>
                                                    <?php if (empty($knowledgeItem["responses"])): ?>
                                                        <p class="response-none">Belum ada response.</p>
                                                    <?php else: ?>
                                                        <ul class="response-list">
                                                            <?php foreach ($knowledgeItem["responses"] as $responseRow): ?>
                                                                <li><?php echo h($responseRow["response"]); ?></li>
                                                            <?php endforeach; ?>
                                                        </ul>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <script>
                            function sdrAddResponse(wrapId, fieldName) {
                                var wrap = document.getElementById(wrapId);
                                if (!wrap) {
                                    return;
                                }
                                var row = document.createElement("div");
                                row.className = "resp-row";

                                var textarea = document.createElement("textarea");
                                textarea.name = fieldName;
                                textarea.rows = 2;
                                textarea.maxLength = 2000;
                                textarea.placeholder = "Tulis response...";

                                var remove = document.createElement("button");
                                remove.type = "button";
                                remove.className = "link-danger";
                                remove.textContent = "Hapus";
                                remove.onclick = function () { row.remove(); };

                                row.appendChild(textarea);
                                row.appendChild(remove);
                                wrap.appendChild(row);
                                textarea.focus();
                            }
                            </script>
                        <?php endif; ?>
                    </section>
                <?php elseif ($page === "password"): ?>
                    <section class="panel content-card">
                        <div class="card-head">
                            <h2>Ganti Password</h2>
                            <p>Ubah password akun Anda. Password baru minimal 8 karakter.</p>
                        </div>

                        <?php if ($passwordNotice !== ""): ?>
                            <div class="alert success content-alert"><?php echo h($passwordNotice); ?></div>
                        <?php endif; ?>

                        <?php if ($passwordError !== ""): ?>
                            <div class="alert error content-alert"><?php echo h($passwordError); ?></div>
                        <?php endif; ?>

                        <div class="password-layout">
                            <form method="post" action="<?php echo h(app_url("index.php?page=password")); ?>" class="admin-form password-form">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="change_password">

                                <label class="field">
                                    <span>Password Saat Ini</span>
                                    <input type="password" name="current_password" required autocomplete="current-password">
                                </label>

                                <label class="field">
                                    <span>Password Baru</span>
                                    <input type="password" name="new_password" minlength="8" required autocomplete="new-password" placeholder="Minimal 8 karakter">
                                </label>

                                <label class="field">
                                    <span>Konfirmasi Password Baru</span>
                                    <input type="password" name="confirm_password" minlength="8" required autocomplete="new-password">
                                </label>

                                <div class="form-actions">
                                    <button type="submit">Simpan Password</button>
                                </div>
                            </form>
                        </div>
                    </section>
                <?php else: ?>
                    <section class="panel content-card">
                        <div class="card-head">
                            <h2><?php echo h($currentPage["title"]); ?></h2>
                            <p><?php echo h($currentPage["desc"]); ?></p>
                        </div>
                        <div class="placeholder">
                            <div class="placeholder-icon" aria-hidden="true"><?php echo h($currentPage["icon"]); ?></div>
                            <h3>Halaman sedang disiapkan</h3>
                            <p>Struktur dashboard dan hak akses sudah aktif. Isi halaman ini akan ditambahkan berikutnya.</p>
                        </div>
                    </section>
                <?php endif; ?>
            </main>
        </div>
    </div>
<?php endif; ?>
</body>
</html>
