<?php
/**
 * API REST JSON para integração entre o aplicativo Android Acesso+ e o site (mesmo banco no Supabase).
 *
 * Este arquivo é publicado junto com o site (pasta site/, hospedada no Railway).
 * A constante BASE_URL em app/src/main/java/com/example/acessomais/ApiClient.java deve apontar para
 * https://SEU-DOMINIO.up.railway.app/api_app.php
 */

error_reporting(0);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/inc/email.php';

if (!isset($con) || !$con) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => 'Falha ao conectar ao banco de dados.']);
    exit;
}

function responder($dados, $statusHttp = 200) {
    http_response_code($statusHttp);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}

function lerEntradaJson() {
    $raw = file_get_contents('php://input');
    if ($raw) {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            return $json;
        }
    }
    return $_POST;
}

function apenasDigitos($texto) {
    return preg_replace('/\D/', '', (string)$texto);
}

function montarUsuarioJson($row) {
    $idUser = (int)$row['Id_User'];
    $idPlano = isset($row['Id_Plano']) && $row['Id_Plano'] !== null ? (int)$row['Id_Plano'] : 2;
    $nomePlano = !empty($row['Nome_Plano']) ? $row['Nome_Plano'] : 'Plus';
    $precoPlano = isset($row['Preco']) && $row['Preco'] !== null ? (float)$row['Preco'] : 149.90;
    $statusPagamento = !empty($row['Status_Pagamento']) ? $row['Status_Pagamento'] : 'Pendente';

    $matricula = sprintf('%09d', $idUser);
    $carteirinha = '4582 ' . substr($matricula, 0, 4) . ' ' . substr($matricula, 4, 4) . ' ' . sprintf('%04d', $idUser);

    return [
        'id' => $idUser,
        'nome' => $row['Nome_User'] ?? '',
        'email' => $row['Email_User'] ?? '',
        'cpf' => $row['CPF_User'] ?? '',
        'telefone' => $row['Num_Tel_User'] ?? '',
        'data_nascimento' => $row['Dta_Nasc_User'] ?? '',
        'cidade' => $row['Cidade_User'] ?? '',
        'numero_carteirinha' => $carteirinha,
        'matricula' => $matricula,
        'id_plano' => $idPlano,
        'plano' => $nomePlano,
        'preco_plano' => $precoPlano,
        'status_pagamento' => $statusPagamento,
        'validade' => date('m/Y', strtotime('+1 year')),
        'categoria' => 'PCD',
        'dois_fatores' => valorBooleano($row['Dois_Fatores'] ?? false)
    ];
}

/** O PostgreSQL pode devolver booleanos como true/false ou como 't'/'f'. */
function valorBooleano($valor) {
    return $valor === true || $valor === 1 || $valor === '1' || $valor === 't' || $valor === 'true';
}

// =========================================================================
// CÓDIGOS POR E-MAIL (verificação em duas etapas e recuperação de senha)
// O código tem 6 dígitos, é gravado criptografado (password_hash), vale poucos minutos
// e aceita no máximo 5 tentativas. Cada código serve para uma única finalidade.
// =========================================================================
const CODIGO_MAX_TENTATIVAS = 5;
const CODIGO_INTERVALO_REENVIO = 60; // segundos entre um envio e outro

/** Esconde parte do e-mail para mostrar na tela: jo****@gmail.com */
function mascararEmail($email) {
    $partes = explode('@', (string)$email, 2);
    if (count($partes) !== 2) return $email;
    $inicio = mb_substr($partes[0], 0, 2);
    return $inicio . str_repeat('*', max(2, mb_strlen($partes[0]) - 2)) . '@' . $partes[1];
}

/**
 * Gera um código, grava no cadastro do paciente e envia por e-mail.
 * Retorna ['ok' => true] ou ['ok' => false, 'erro' => ..., 'status' => ...].
 * Se um código da mesma finalidade foi enviado há menos de 60 s, não envia outro (evita spam).
 */
function gerarEEnviarCodigo($con, $row, $finalidade, $motivo, $minutos) {
    if (!email_configurado()) {
        return ['ok' => false, 'erro' => 'O envio de e-mails não está configurado no servidor.', 'status' => 503];
    }
    $idUser = (int)$row['Id_User'];
    $ultimoEnvio = !empty($row['Envio_Codigo']) ? strtotime($row['Envio_Codigo']) : 0;
    $aindaValido = !empty($row['Expiracao_Codigo']) && strtotime($row['Expiracao_Codigo']) >= time();
    $espera = CODIGO_INTERVALO_REENVIO - (time() - $ultimoEnvio);
    if (($row['Finalidade_Codigo'] ?? '') === $finalidade && $aindaValido && $espera > 0) {
        return ['ok' => false, 'erro' => "Aguarde $espera segundos para pedir um novo código.", 'status' => 429, 'ja_enviado' => true];
    }

    $codigo = (string)random_int(100000, 999999);
    $con->query(
        "UPDATE Cadastro_Users SET Codigo_Verificacao = ?, Finalidade_Codigo = ?, Expiracao_Codigo = ?,
                Tentativas_Codigo = 0, Envio_Codigo = ? WHERE Id_User = ?",
        [password_hash($codigo, PASSWORD_DEFAULT), $finalidade, date('Y-m-d H:i:s', time() + $minutos * 60), date('Y-m-d H:i:s'), $idUser]
    );
    if (!enviar_codigo_por_email($row['Email_User'], $row['Nome_User'] ?? '', $codigo, $motivo, $minutos)) {
        return ['ok' => false, 'erro' => 'Não foi possível enviar o e-mail agora. Tente novamente em instantes.', 'status' => 502];
    }
    return ['ok' => true];
}

/**
 * Confere o código digitado. Em caso de acerto, apaga o código (não pode ser usado de novo).
 * Retorna null se estiver certo ou a mensagem de erro.
 */
function conferirCodigo($con, $row, $finalidade, $codigoDigitado) {
    $codigoDigitado = apenasDigitos($codigoDigitado);
    if (($row['Finalidade_Codigo'] ?? '') !== $finalidade || empty($row['Codigo_Verificacao'])
        || empty($row['Expiracao_Codigo']) || strtotime($row['Expiracao_Codigo']) < time()) {
        return 'Código expirado. Peça um novo código.';
    }
    if ((int)($row['Tentativas_Codigo'] ?? 0) >= CODIGO_MAX_TENTATIVAS) {
        return 'Muitas tentativas erradas. Peça um novo código.';
    }
    if (strlen($codigoDigitado) !== 6 || !password_verify($codigoDigitado, $row['Codigo_Verificacao'])) {
        $con->query("UPDATE Cadastro_Users SET Tentativas_Codigo = COALESCE(Tentativas_Codigo, 0) + 1 WHERE Id_User = ?", [(int)$row['Id_User']]);
        $restantes = CODIGO_MAX_TENTATIVAS - (int)($row['Tentativas_Codigo'] ?? 0) - 1;
        return $restantes > 0 ? "Código incorreto. Você ainda tem $restantes tentativa(s)." : 'Muitas tentativas erradas. Peça um novo código.';
    }
    $con->query(
        "UPDATE Cadastro_Users SET Codigo_Verificacao = NULL, Finalidade_Codigo = NULL, Expiracao_Codigo = NULL,
                Tentativas_Codigo = 0 WHERE Id_User = ?",
        [(int)$row['Id_User']]
    );
    return null;
}

/** Busca o paciente (com o plano) pelo ID. */
function buscarPacientePorId($con, $idUser) {
    $res = $con->query(
        "SELECT u.*, p.Nome_Plano, p.Preco FROM Cadastro_Users u
         LEFT JOIN Planos p ON u.Id_Plano = p.Id_Plano WHERE u.Id_User = ? LIMIT 1",
        [(int)$idUser]
    );
    return $res ? $res->fetch_assoc() : null;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$body = lerEntradaJson();
if (empty($action) && isset($body['action'])) {
    $action = $body['action'];
}

switch ($action) {

    // =========================================================================
    // 1. STATUS / HEALTHCHECK
    // =========================================================================
    case 'ping':
        responder(['ok' => true, 'mensagem' => 'API Acesso+ online', 'servidor' => date('Y-m-d H:i:s')]);
        break;

    // =========================================================================
    // 2. LISTAR PLANOS DO CONVÊNIO (TABELA Planos)
    // =========================================================================
    case 'planos':
        $sql = "SELECT Id_Plano, Nome_Plano, Preco FROM Planos ORDER BY Id_Plano ASC";
        $res = $con->query($sql);
        $planos = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $planos[] = [
                    'id' => (int)$row['Id_Plano'],
                    'nome' => $row['Nome_Plano'],
                    'preco' => (float)$row['Preco']
                ];
            }
        }
        responder(['ok' => true, 'planos' => $planos]);
        break;

    // =========================================================================
    // 3. LISTAR MÉDICOS / PROFISSIONAIS CADASTRADOS NO SITE (Cadastro_Profissionais)
    // =========================================================================
    case 'medicos':
        $busca = trim($_GET['busca'] ?? '');
        $especialidade = trim($_GET['especialidade'] ?? '');

        $sql = "SELECT Id_Profissional, Nome_Profissional, Email_Profissional, Registro_Profissional,
                       UF_Registro_Profissional, Rua_Profissional, Numero_Profissional,
                       Bairro_Profissional, Cidade_Profissional, Especialidade_Profissional,
                       Num_Tel_Profissional, Latitude_Profissional, Longitude_Profissional
                FROM Cadastro_Profissionais
                WHERE 1=1";

        $params = [];

        if ($busca !== '') {
            $sql .= " AND (Nome_Profissional ILIKE ? OR Especialidade_Profissional ILIKE ? OR Cidade_Profissional ILIKE ? OR Rua_Profissional ILIKE ?)";
            $like = '%' . $busca . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ($especialidade !== '' && strcasecmp($especialidade, 'Todas') !== 0) {
            $sql .= " AND Especialidade_Profissional ILIKE ?";
            $params[] = '%' . $especialidade . '%';
        }

        $sql .= " ORDER BY Nome_Profissional ASC";

        $res = $con->query($sql, $params);
        if (!$res) {
            responder(['ok' => false, 'erro' => 'Erro ao consultar médicos.'], 500);
        }

        $medicos = [];
        while ($row = $res->fetch_assoc()) {
            $medicos[] = [
                'id' => (int)$row['Id_Profissional'],
                'nome' => $row['Nome_Profissional'] ?? '',
                'email' => $row['Email_Profissional'] ?? '',
                'registro' => trim(($row['Registro_Profissional'] ?? '') . (!empty($row['UF_Registro_Profissional']) ? '/' . $row['UF_Registro_Profissional'] : '')),
                'especialidade' => $row['Especialidade_Profissional'] ?? '',
                'rua' => $row['Rua_Profissional'] ?? '',
                'numero' => $row['Numero_Profissional'] ?? '',
                'bairro' => $row['Bairro_Profissional'] ?? '',
                'cidade' => $row['Cidade_Profissional'] ?? '',
                'telefone' => $row['Num_Tel_Profissional'] ?? '',
                'latitude' => $row['Latitude_Profissional'] ?? '',
                'longitude' => $row['Longitude_Profissional'] ?? ''
            ];
        }

        responder(['ok' => true, 'total' => count($medicos), 'medicos' => $medicos]);
        break;

    // =========================================================================
    // 4. HORÁRIOS DISPONÍVEIS DE UM MÉDICO EM UMA DATA (MESMA REGRA DO SITE)
    // =========================================================================
    case 'horarios':
        $idProfissional = (int)($_GET['medico_id'] ?? 0);
        $dataConsulta = trim($_GET['data'] ?? '');

        if ($idProfissional <= 0 || $dataConsulta === '') {
            responder(['ok' => false, 'erro' => 'Médico e data são obrigatórios.'], 400);
        }

        $horariosExpediente = ['08:00', '09:00', '10:00', '11:00', '13:00', '14:00', '15:00', '16:00', '17:00'];

        $stmt_sql = "SELECT Hora_Consulta FROM Consultas
             WHERE Id_Profissional = ? AND Data_Consulta = ?
               AND Status_Consulta NOT IN ('Cancelado', 'Cancelada')";
        $stmt_params = [$idProfissional, $dataConsulta];
        $res = $con->query($stmt_sql, $stmt_params);

        $ocupados = [];
        while ($row = $res->fetch_assoc()) {
            $ocupados[] = substr($row['Hora_Consulta'], 0, 5);
        }

        $disponiveis = array_values(array_diff($horariosExpediente, $ocupados));
        responder(['ok' => true, 'horarios' => $disponiveis]);
        break;

    // =========================================================================
    // 5. LOGIN DE PACIENTE (Cadastro_Users + Planos)
    // =========================================================================
    case 'login':
        $login = trim($body['login'] ?? '');
        $senha = (string)($body['senha'] ?? '');

        if ($login === '' || $senha === '') {
            responder(['ok' => false, 'erro' => 'Informe e-mail ou CPF e a senha.'], 400);
        }

        garantir_estrutura($con);
        $cpfLimpo = apenasDigitos($login);

        $stmt_sql = "SELECT u.*, p.Nome_Plano, p.Preco
             FROM Cadastro_Users u
             LEFT JOIN Planos p ON u.Id_Plano = p.Id_Plano
             WHERE (u.Email_User = ? OR u.CPF_User = ? OR REPLACE(REPLACE(u.CPF_User, '.', ''), '-', '') = ?)
             LIMIT 1";
        $stmt_params = [$login, $login, $cpfLimpo];
        $res = $con->query($stmt_sql, $stmt_params);

        $row = $res ? $res->fetch_assoc() : null;
        if ($row && login_senha_ok($senha, $row['Senha_User'])) {
            // Cadastros antigos (senha sem criptografia) são convertidos para hash no primeiro login
            if (!MODO_APRESENTACAO && senha_precisa_hash($row['Senha_User'])) {
                $con->query("UPDATE Cadastro_Users SET Senha_User = ? WHERE Id_User = ?", [senha_hash($senha), (int)$row['Id_User']]);
            }
            // Verificação em duas etapas: a senha está certa, mas o app ainda precisa do código enviado por e-mail
            if (valorBooleano($row['Dois_Fatores'] ?? false)) {
                $envio = gerarEEnviarCodigo($con, $row, 'login', 'entrar no aplicativo', 10);
                if (!$envio['ok'] && empty($envio['ja_enviado'])) {
                    responder(['ok' => false, 'erro' => $envio['erro']], $envio['status']);
                }
                responder([
                    'ok' => true,
                    'requer_2fa' => true,
                    'id_user' => (int)$row['Id_User'],
                    'email_mascarado' => mascararEmail($row['Email_User']),
                    'aviso' => $envio['ok'] ? '' : $envio['erro'],
                ]);
            }
            responder(['ok' => true, 'usuario' => montarUsuarioJson($row)]);
        }
        responder(['ok' => false, 'erro' => 'E-mail/CPF ou senha inválidos.'], 401);
        break;

    // =========================================================================
    // 6. CADASTRO DE PACIENTE (Cadastro_Users)
    // =========================================================================
    case 'cadastro':
        $nome = trim($body['nome'] ?? '');
        $email = trim($body['email'] ?? '');
        $cpf = trim($body['cpf'] ?? '');
        $senha = (string)($body['senha'] ?? '');
        $telefone = trim($body['telefone'] ?? '(11) 90000-0000');
        $idPlano = isset($body['id_plano']) ? (int)$body['id_plano'] : 2;
        if ($idPlano <= 0) $idPlano = 2;

        if ($nome === '' || $email === '' || $cpf === '' || $senha === '') {
            responder(['ok' => false, 'erro' => 'Preencha nome, e-mail, CPF e senha.'], 400);
        }

        $cpfLimpo = apenasDigitos($cpf);
        if (!cpf_valido($cpfLimpo)) {
            responder(['ok' => false, 'erro' => 'CPF inválido. Confira os números digitados.'], 400);
        }
        if (strlen($cpfLimpo) === 11) {
            $cpfFormatado = substr($cpfLimpo, 0, 3) . '.' . substr($cpfLimpo, 3, 3) . '.' . substr($cpfLimpo, 6, 3) . '-' . substr($cpfLimpo, 9, 2);
        } else {
            $cpfFormatado = $cpf;
        }

        // Verifica duplicidade
        $stmtCheck_sql = "SELECT Id_User FROM Cadastro_Users
             WHERE Email_User = ? OR CPF_User = ? OR REPLACE(REPLACE(CPF_User, '.', ''), '-', '') = ?
             LIMIT 1";
        $stmtCheck_params = [$email, $cpfFormatado, $cpfLimpo];
        $resCheck = $con->query($stmtCheck_sql, $stmtCheck_params);
        if ($resCheck && $resCheck->num_rows > 0) {
            responder(['ok' => false, 'erro' => 'Este CPF ou e-mail já está cadastrado no sistema.'], 409);
        }

        $dtaNasc = trim($body['data_nasc'] ?? '2000-01-01');
        $genero = trim($body['genero'] ?? 'Não informado');
        $estCivil = trim($body['est_civil'] ?? 'Não informado');
        $cep = trim($body['cep'] ?? '00000-000');
        $numero = trim($body['numero'] ?? 'S/N');
        $statusPag = 'Pendente';

        $stmtIns_sql = "INSERT INTO Cadastro_Users
                (Nome_User, Dta_Nasc_User, Genero_User, CPF_User, Est_Civil_User, Num_Tel_User,
                 CEP_User, Numero_User, Email_User, Senha_User, Id_Plano, Status_Pagamento)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             RETURNING Id_User";
        $stmtIns_params = [$nome, $dtaNasc, $genero, $cpfFormatado, $estCivil, $telefone, $cep, $numero, $email, senha_hash($senha), $idPlano, $statusPag];
        $stmtIns_res = $con->query($stmtIns_sql, $stmtIns_params);
        if (!$stmtIns_res) {
            $erroSql = $con->error;
            responder(['ok' => false, 'erro' => 'Erro ao cadastrar paciente: ' . $erroSql], 500);
        }

        $novoId = (int)$stmtIns_res->fetch_assoc()['Id_User'];

        $stmtBusca_sql = "SELECT u.*, p.Nome_Plano, p.Preco
             FROM Cadastro_Users u
             LEFT JOIN Planos p ON u.Id_Plano = p.Id_Plano
             WHERE u.Id_User = ? LIMIT 1";
        $stmtBusca_params = [$novoId];
        $stmtBusca_res = $con->query($stmtBusca_sql, $stmtBusca_params);
        $row = $stmtBusca_res ? $stmtBusca_res->fetch_assoc() : null;

        responder(['ok' => true, 'usuario' => montarUsuarioJson($row)]);
        break;

    // =========================================================================
    // 7. CONSULTAR PERFIL ATUALIZADO DO PACIENTE (PLANO E SITUAÇÃO PAGAMENTO)
    // =========================================================================
    case 'perfil':
        $idUser = (int)($_GET['id_user'] ?? $body['id_user'] ?? 0);
        if ($idUser <= 0) {
            responder(['ok' => false, 'erro' => 'ID do paciente obrigatório.'], 400);
        }

        $stmt_sql = "SELECT u.*, p.Nome_Plano, p.Preco
             FROM Cadastro_Users u
             LEFT JOIN Planos p ON u.Id_Plano = p.Id_Plano
             WHERE u.Id_User = ? LIMIT 1";
        $stmt_params = [$idUser];
        $res = $con->query($stmt_sql, $stmt_params);

        if ($row = $res->fetch_assoc()) {
            responder(['ok' => true, 'usuario' => montarUsuarioJson($row)]);
        }
        responder(['ok' => false, 'erro' => 'Paciente não encontrado.'], 404);
        break;

    // =========================================================================
    // 8. ATUALIZAR PERFIL DO PACIENTE
    // =========================================================================
    case 'atualizar_perfil':
        $idUser = (int)($body['id_user'] ?? 0);
        $nome = trim($body['nome'] ?? '');
        $email = trim($body['email'] ?? '');
        $cpf = trim($body['cpf'] ?? '');
        $senha = (string)($body['senha'] ?? '');

        if ($idUser <= 0 || $nome === '' || $email === '') {
            responder(['ok' => false, 'erro' => 'Dados inválidos para atualização.'], 400);
        }

        if ($senha !== '') {
            $stmt_sql = "UPDATE Cadastro_Users SET Nome_User = ?, Email_User = ?, CPF_User = ?, Senha_User = ? WHERE Id_User = ?";
            $stmt_params = [$nome, $email, $cpf, senha_hash($senha), $idUser];
        } else {
            $stmt_sql = "UPDATE Cadastro_Users SET Nome_User = ?, Email_User = ?, CPF_User = ? WHERE Id_User = ?";
            $stmt_params = [$nome, $email, $cpf, $idUser];
        }

        $ok = $con->query($stmt_sql, $stmt_params) !== false;
        responder(['ok' => (bool)$ok]);
        break;

    // =========================================================================
    // 9. EXCLUIR CONTA DO PACIENTE
    // =========================================================================
    case 'excluir_conta':
        $idUser = (int)($body['id_user'] ?? 0);
        if ($idUser <= 0) {
            responder(['ok' => false, 'erro' => 'ID do paciente inválido.'], 400);
        }
        $stmt_sql = "DELETE FROM Cadastro_Users WHERE Id_User = ?";
        $stmt_params = [$idUser];
        $ok = $con->query($stmt_sql, $stmt_params) !== false;
        responder(['ok' => (bool)$ok]);
        break;

    // =========================================================================
    // 10. LISTAR CONSULTAS DO PACIENTE (Consultas JOIN Cadastro_Profissionais)
    // =========================================================================
    case 'consultas':
        $idUser = (int)($_GET['id_user'] ?? 0);
        if ($idUser <= 0) {
            responder(['ok' => false, 'erro' => 'ID do paciente obrigatório.'], 400);
        }

        $stmt_sql = "SELECT c.Id_Consulta, c.Id_User, c.Id_Profissional, c.Data_Consulta, c.Hora_Consulta,
                    c.Status_Consulta, c.Observacoes_Medico,
                    p.Nome_Profissional, p.Especialidade_Profissional,
                    p.Rua_Profissional, p.Numero_Profissional, p.Bairro_Profissional, p.Cidade_Profissional
             FROM Consultas c
             INNER JOIN Cadastro_Profissionais p ON c.Id_Profissional = p.Id_Profissional
             WHERE c.Id_User = ?
             ORDER BY c.Data_Consulta DESC, c.Hora_Consulta DESC";
        $stmt_params = [$idUser];
        $res = $con->query($stmt_sql, $stmt_params);

        $consultas = [];
        while ($row = $res->fetch_assoc()) {
            $dataBr = !empty($row['Data_Consulta']) ? date('d/m/Y', strtotime($row['Data_Consulta'])) : '';
            $horaBr = !empty($row['Hora_Consulta']) ? substr($row['Hora_Consulta'], 0, 5) : '';
            $endereco = trim(
                ($row['Rua_Profissional'] ?? '') .
                (!empty($row['Numero_Profissional']) ? ', ' . $row['Numero_Profissional'] : '') .
                (!empty($row['Cidade_Profissional']) ? ' - ' . $row['Cidade_Profissional'] : '')
            );

            $consultas[] = [
                'id' => (int)$row['Id_Consulta'],
                'usuario_id' => (int)$row['Id_User'],
                'profissional_id' => (int)$row['Id_Profissional'],
                'medico' => 'Dr(a). ' . ($row['Nome_Profissional'] ?? ''),
                'especialidade' => $row['Especialidade_Profissional'] ?? '',
                'clinica' => !empty($row['Cidade_Profissional']) ? 'Consultório - ' . $row['Cidade_Profissional'] : 'Rede Credenciada Acesso+',
                'endereco' => $endereco,
                'data' => $dataBr,
                'data_iso' => $row['Data_Consulta'] ?? '',
                'horario' => $horaBr,
                'modalidade' => 'Presencial',
                'status' => $row['Status_Consulta'] ?? 'Pendente',
                'observacoes' => $row['Observacoes_Medico'] ?? ''
            ];
        }

        responder(['ok' => true, 'consultas' => $consultas]);
        break;

    // =========================================================================
    // 11. AGENDAR CONSULTA (TABELA Consultas)
    // =========================================================================
    case 'agendar':
        $idUser = (int)($body['id_user'] ?? 0);
        $idProfissional = (int)($body['id_profissional'] ?? 0);
        $dataIso = trim($body['data'] ?? '');
        $hora = trim($body['hora'] ?? '');

        if ($idUser <= 0 || $idProfissional <= 0 || $dataIso === '' || $hora === '') {
            responder(['ok' => false, 'erro' => 'Informe paciente, profissional, data e horário.'], 400);
        }

        // Força hora cheia no mesmo padrão do FfazerAgendamento.php
        $horaFormatada = date('H:00:00', strtotime($hora));

        // Verifica conflito de horário para o mesmo profissional
        $stmtConf_sql = "SELECT Id_Consulta FROM Consultas
             WHERE Id_Profissional = ? AND Data_Consulta = ? AND Hora_Consulta = ?
               AND Status_Consulta NOT IN ('Cancelado', 'Cancelada')
             LIMIT 1";
        $stmtConf_params = [$idProfissional, $dataIso, $horaFormatada];
        $resConf = $con->query($stmtConf_sql, $stmtConf_params);
        if ($resConf && $resConf->num_rows > 0) {
            responder(['ok' => false, 'erro' => 'Este médico já possui um agendamento nesta data e horário.'], 409);
        }

        $status = 'Pendente';
        $stmtIns_sql = "INSERT INTO Consultas (Id_User, Id_Profissional, Data_Consulta, Hora_Consulta, Status_Consulta)
             VALUES (?, ?, ?, ?, ?)
             RETURNING Id_Consulta";
        $stmtIns_params = [$idUser, $idProfissional, $dataIso, $horaFormatada, $status];
        $stmtIns_res = $con->query($stmtIns_sql, $stmtIns_params);
        if ($stmtIns_res) {
            $idConsulta = (int)$stmtIns_res->fetch_assoc()['Id_Consulta'];
            responder(['ok' => true, 'id_consulta' => $idConsulta, 'mensagem' => 'Consulta agendada com sucesso!']);
        }

        $erroSql = $con->error;
        responder(['ok' => false, 'erro' => 'Erro ao salvar consulta: ' . $erroSql], 500);
        break;

    // =========================================================================
    // 12. CANCELAR CONSULTA
    // =========================================================================
    case 'cancelar_consulta':
        $idConsulta = (int)($body['id_consulta'] ?? 0);
        $idUser = (int)($body['id_user'] ?? 0);

        if ($idConsulta <= 0 || $idUser <= 0) {
            responder(['ok' => false, 'erro' => 'Dados inválidos para cancelamento.'], 400);
        }

        $stmt_sql = "UPDATE Consultas SET Status_Consulta = 'Cancelada' WHERE Id_Consulta = ? AND Id_User = ?";
        $stmt_params = [$idConsulta, $idUser];
        $ok = $con->query($stmt_sql, $stmt_params) !== false;
        responder(['ok' => (bool)$ok]);
        break;

    // =========================================================================
    // 13. ALTERAR PLANO DO PACIENTE (Cadastro_Users.Id_Plano)
    // =========================================================================
    case 'alterar_plano':
        $idUser = (int)($body['id_user'] ?? 0);
        $idPlano = (int)($body['id_plano'] ?? 0);
        $nomePlano = trim($body['nome_plano'] ?? '');

        if ($idUser <= 0) {
            responder(['ok' => false, 'erro' => 'ID do paciente obrigatório.'], 400);
        }

        if ($idPlano <= 0 && $nomePlano !== '') {
            $stmtPlano_sql = "SELECT Id_Plano FROM Planos WHERE LOWER(Nome_Plano) = LOWER(?) LIMIT 1";
            $stmtPlano_params = [$nomePlano];
            $stmtPlano_res = $con->query($stmtPlano_sql, $stmtPlano_params);
            $rowP = $stmtPlano_res ? $stmtPlano_res->fetch_assoc() : null;
            if ($rowP) {
                $idPlano = (int)$rowP['Id_Plano'];
            }
        }

        if ($idPlano <= 0) {
            responder(['ok' => false, 'erro' => 'Plano inválido.'], 400);
        }

        // Mesma regra do site (aba Meu plano): a fatura em aberto do mês passa a ter o valor do novo plano
        require_once __DIR__ . '/inc/pagamento.php';
        garantir_estrutura($con);
        $troca = trocar_plano($con, $idUser, $idPlano);
        if ($troca['situacao'] === 'erro') {
            responder(['ok' => false, 'erro' => 'Plano ou paciente não encontrado.'], 400);
        }
        responder(['ok' => true, 'id_plano' => $idPlano, 'plano' => $troca['plano']['Nome_Plano'],
            'preco_plano' => (float)$troca['plano']['Preco'], 'situacao' => $troca['situacao'], 'id_fatura' => $troca['id_fatura']]);
        break;

    // =========================================================================
    // 14. PAGAMENTO DO PLANO (Mercado Pago Checkout Pro - mesmas faturas do site)
    // O plano só fica 'Ativo' depois que o Mercado Pago confirma o pagamento
    // (rotas retorno_app e webhook_mp). O app nunca ativa o plano sozinho.
    // =========================================================================
    case 'pagar_plano':
        responder(['ok' => false, 'erro' => 'Atualize o aplicativo: o pagamento agora é feito pelo Mercado Pago.'], 410);
        break;

    // Lista as faturas do paciente (cria a mensalidade do mês se ainda não existir)
    case 'faturas':
        $idUser = (int)($_GET['id_user'] ?? $body['id_user'] ?? 0);
        if ($idUser <= 0) {
            responder(['ok' => false, 'erro' => 'ID do paciente obrigatório.'], 400);
        }
        require_once __DIR__ . '/inc/pagamento.php';
        garantir_estrutura($con);
        fatura_do_mes($con, $idUser);

        $res = $con->query(
            "SELECT f.*, p.Nome_Plano FROM Faturas f
             INNER JOIN Cadastro_Users u ON f.Id_User = u.Id_User
             LEFT JOIN Planos p ON u.Id_Plano = p.Id_Plano
             WHERE f.Id_User = ? ORDER BY f.Id_Fatura DESC",
            [$idUser]
        );
        $faturas = [];
        $hoje = date('Y-m-d');
        while ($res && ($f = $res->fetch_assoc())) {
            $pago = strtolower((string)$f['Status_Fatura']) === 'pago';
            $vencimento = (string)($f['Data_Vencimento'] ?? '');
            $situacao = $pago ? 'Pago' : (($vencimento !== '' && substr($vencimento, 0, 10) < $hoje) ? 'Vencido' : 'Pendente');
            $faturas[] = [
                'id' => (int)$f['Id_Fatura'],
                'referencia' => !empty($f['Descricao']) ? $f['Descricao'] . ' (' . $f['Mes_Referencia'] . ')' : 'Mensalidade ' . $f['Mes_Referencia'],
                'plano' => $f['Nome_Plano'] ?? '',
                'valor' => (float)$f['Valor'],
                'vencimento' => $vencimento !== '' ? date('d/m/Y', strtotime($vencimento)) : '',
                'data_pagamento' => !empty($f['Data_Pagamento']) ? date('d/m/Y', strtotime($f['Data_Pagamento'])) : '',
                'situacao' => $situacao,
                'aguardando_confirmacao' => !$pago && !empty($f['Id_Pagamento_MP']),
            ];
        }
        $perfil = buscarPacientePorId($con, $idUser);
        responder(['ok' => true, 'faturas' => $faturas,
            'status_pagamento' => $perfil['Status_Pagamento'] ?? 'Pendente']);
        break;

    // Cria o checkout do Mercado Pago para uma fatura e devolve o link para o app abrir
    case 'checkout':
        $idUser = (int)($body['id_user'] ?? 0);
        $idFatura = (int)($body['id_fatura'] ?? 0);
        if ($idUser <= 0) {
            responder(['ok' => false, 'erro' => 'ID do paciente obrigatório.'], 400);
        }
        require_once __DIR__ . '/inc/pagamento.php';
        garantir_estrutura($con);
        if ($idFatura <= 0) {
            $aberta = fatura_em_aberto($con, $idUser) ?: fatura_do_mes($con, $idUser);
            $idFatura = $aberta ? (int)$aberta['Id_Fatura'] : 0;
        }
        if ($idFatura <= 0) {
            responder(['ok' => false, 'erro' => 'Nenhuma fatura em aberto para pagar.'], 404);
        }

        $api = url_base_site() . '/api_app.php';
        $checkout = checkout_mercado_pago($con, $idFatura, $idUser, [
            'back_urls' => [
                'success' => $api . '?action=retorno_app',
                'failure' => $api . '?action=retorno_app',
                'pending' => $api . '?action=retorno_app',
            ],
            'notification_url' => $api . '?action=webhook_mp',
        ]);
        if (isset($checkout['url'])) {
            responder(['ok' => true, 'url' => $checkout['url'], 'id_fatura' => $idFatura]);
        }
        responder(['ok' => false, 'erro' => $checkout['erro'] ?? 'Não foi possível iniciar o pagamento.'], 502);
        break;

    // Página para onde o Mercado Pago manda o paciente depois de pagar pelo app.
    // Confere o pagamento na API oficial e devolve o paciente para o aplicativo.
    case 'retorno_app':
        require_once __DIR__ . '/inc/pagamento.php';
        garantir_estrutura($con);
        $paymentId = (string)($_GET['payment_id'] ?? $_GET['collection_id'] ?? '');
        $statusUrl = strtolower((string)($_GET['status'] ?? $_GET['collection_status'] ?? ''));
        if ($paymentId !== '' && $paymentId !== 'null') {
            $status = confirmar_pagamento_mp($con, $paymentId)['status'];
        } else {
            // Sem payment_id: o paciente desistiu ou o pagamento foi recusado antes de existir
            $status = ($statusUrl === 'pending' || $statusUrl === 'in_process') ? 'pendente' : 'falha';
        }
        if ($status === 'erro') $status = 'pendente'; // o webhook confirma depois

        $deepLink = 'acessomais://pagamento?status=' . urlencode($status);
        $mensagens = [
            'aprovado' => 'Pagamento aprovado! Seu plano está ativo.',
            'pendente' => 'Pagamento em processamento. O app atualiza assim que for confirmado.',
            'valor' => 'O valor pago é menor que o valor da fatura. Gere um novo pagamento no app.',
            'falha' => 'O pagamento não foi concluído.',
        ];
        $msg = $mensagens[$status] ?? $mensagens['falha'];

        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="pt-br"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Acesso+ | Pagamento</title>'
            . '<style>body{font-family:sans-serif;background:#F4F7FB;color:#123B70;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:16px;text-align:center}'
            . 'a{display:inline-block;margin-top:18px;background:#2668D7;color:#fff;padding:14px 24px;border-radius:12px;text-decoration:none;font-weight:bold}</style>'
            . '</head><body><div><h2>' . htmlspecialchars($msg) . '</h2>'
            . '<a href="' . htmlspecialchars($deepLink) . '">Voltar para o app</a></div>'
            . '<script>window.location.href = ' . json_encode($deepLink) . ';</script>'
            . '</body></html>';
        exit;

    // Webhook do Mercado Pago: avisa quando um pagamento é criado/aprovado (ex.: PIX pago depois)
    case 'webhook_mp':
        require_once __DIR__ . '/inc/pagamento.php';
        garantir_estrutura($con);
        $tipo = (string)($body['type'] ?? $_GET['type'] ?? $_GET['topic'] ?? '');
        $paymentId = (string)($body['data']['id'] ?? $_GET['data_id'] ?? $_GET['id'] ?? '');
        if ($tipo === 'payment' && $paymentId !== '') {
            $r = confirmar_pagamento_mp($con, $paymentId);
            error_log('[Acesso+] Webhook MP pagamento ' . $paymentId . ': ' . $r['status']);
        }
        // Sempre 200, senão o Mercado Pago fica reenviando a notificação
        responder(['ok' => true]);
        break;

    // =========================================================================
    // 15. LOGIN - 2ª ETAPA: confere o código enviado por e-mail e libera o acesso
    // =========================================================================
    case 'login_2fa':
        garantir_estrutura($con);
        $row = buscarPacientePorId($con, (int)($body['id_user'] ?? 0));
        if (!$row) {
            responder(['ok' => false, 'erro' => 'Paciente não encontrado.'], 404);
        }
        $erro = conferirCodigo($con, $row, 'login', $body['codigo'] ?? '');
        if ($erro !== null) {
            responder(['ok' => false, 'erro' => $erro], 401);
        }
        responder(['ok' => true, 'usuario' => montarUsuarioJson($row)]);
        break;

    // =========================================================================
    // 16. VERIFICAÇÃO EM DUAS ETAPAS - envia código para ativar ou desativar
    // =========================================================================
    case 'codigo_2fa':
        garantir_estrutura($con);
        $row = buscarPacientePorId($con, (int)($body['id_user'] ?? 0));
        if (!$row) {
            responder(['ok' => false, 'erro' => 'Paciente não encontrado.'], 404);
        }
        $ativar = !empty($body['ativar']);
        $envio = gerarEEnviarCodigo(
            $con, $row,
            $ativar ? 'ativar_2fa' : 'desativar_2fa',
            $ativar ? 'ativar a verificação em duas etapas' : 'desativar a verificação em duas etapas',
            10
        );
        if (!$envio['ok'] && empty($envio['ja_enviado'])) {
            responder(['ok' => false, 'erro' => $envio['erro']], $envio['status']);
        }
        responder(['ok' => true, 'email_mascarado' => mascararEmail($row['Email_User']), 'aviso' => $envio['ok'] ? '' : $envio['erro']]);
        break;

    // =========================================================================
    // 17. VERIFICAÇÃO EM DUAS ETAPAS - confere o código e liga/desliga
    // =========================================================================
    case 'confirmar_2fa':
        garantir_estrutura($con);
        $row = buscarPacientePorId($con, (int)($body['id_user'] ?? 0));
        if (!$row) {
            responder(['ok' => false, 'erro' => 'Paciente não encontrado.'], 404);
        }
        $ativar = !empty($body['ativar']);
        $erro = conferirCodigo($con, $row, $ativar ? 'ativar_2fa' : 'desativar_2fa', $body['codigo'] ?? '');
        if ($erro !== null) {
            responder(['ok' => false, 'erro' => $erro], 401);
        }
        $con->query("UPDATE Cadastro_Users SET Dois_Fatores = " . ($ativar ? 'TRUE' : 'FALSE') . " WHERE Id_User = ?", [(int)$row['Id_User']]);
        responder(['ok' => true, 'dois_fatores' => $ativar]);
        break;

    // =========================================================================
    // 18. ESQUECI MINHA SENHA (APP) - envia um código de 6 dígitos para o e-mail
    // A resposta é a mesma exista ou não o e-mail, para não revelar quem tem conta.
    // =========================================================================
    case 'esqueci_senha':
        garantir_estrutura($con);
        $email = trim($body['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            responder(['ok' => false, 'erro' => 'Informe um e-mail válido.'], 400);
        }
        if (!email_configurado()) {
            responder(['ok' => false, 'erro' => 'O envio de e-mails não está configurado no servidor.'], 503);
        }
        $res = $con->query("SELECT * FROM Cadastro_Users WHERE LOWER(Email_User) = LOWER(?) LIMIT 1", [$email]);
        $row = $res ? $res->fetch_assoc() : null;
        if ($row) {
            $envio = gerarEEnviarCodigo($con, $row, 'senha', 'redefinir sua senha', 15);
            if (!$envio['ok'] && $envio['status'] === 502) {
                responder(['ok' => false, 'erro' => $envio['erro']], 502);
            }
        }
        responder(['ok' => true, 'mensagem' => 'Se o e-mail estiver cadastrado, enviamos um código de 6 dígitos.']);
        break;

    // =========================================================================
    // 19. REDEFINIR SENHA (APP) - confere o código e grava a nova senha
    // =========================================================================
    case 'redefinir_senha':
        garantir_estrutura($con);
        $email = trim($body['email'] ?? '');
        $novaSenha = (string)($body['senha'] ?? '');
        // Mesmas regras de senha do cadastro e da recuperação pelo site (conexao.php)
        $faltando = problemas_senha($novaSenha);
        if ($faltando) {
            responder(['ok' => false, 'erro' => 'A nova senha precisa ' . implode(', ', $faltando) . '.'], 400);
        }
        $res = $con->query("SELECT * FROM Cadastro_Users WHERE LOWER(Email_User) = LOWER(?) LIMIT 1", [$email]);
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row) {
            responder(['ok' => false, 'erro' => 'Código expirado. Peça um novo código.'], 401);
        }
        $erro = conferirCodigo($con, $row, 'senha', $body['codigo'] ?? '');
        if ($erro !== null) {
            responder(['ok' => false, 'erro' => $erro], 401);
        }
        $con->query("UPDATE Cadastro_Users SET Senha_User = ?, Token_Senha = NULL, Expiracao_Token = NULL WHERE Id_User = ?",
            [senha_hash($novaSenha), (int)$row['Id_User']]);
        responder(['ok' => true, 'mensagem' => 'Senha alterada com sucesso.']);
        break;

    default:
        responder(['ok' => false, 'erro' => 'Ação não reconhecida.'], 400);
        break;
}
?>
