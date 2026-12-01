<?php
    session_start();
    if(!isset($_SESSION['CPF']) || !isset($_SESSION['nome']) || !isset($_SESSION['tipo_conta']) || $_SESSION['tipo_conta'] != 'paciente') {
        header("location: loginUser.html?voltar=redeCredenciada.php");
        exit();
    }
    $nomeCompleto = $_SESSION['nome'];
    $primeiroNome = explode(' ', trim($nomeCompleto))[0];
    include "conexao.php";

    $IdUsuario = (int)($_SESSION['id'] ?? 0);

    // Ponto de referência do mapa.
    // Para a apresentação do TCC, usamos a ETEC LAURO GOMES (Rudge Ramos, São Bernardo do Campo)
    // como ponto de partida, em vez do CEP do cadastro de cada paciente.
    // Para voltar a usar o endereço do paciente depois, troque o bloco abaixo pela consulta comentada.
    $latPaciente = -23.6508;   // Etec Lauro Gomes — Rua Áurea, 171, Rudge Ramos, SBC
    $lngPaciente = -46.5614;
    $temLocalizacao = true;
    $cidadePaciente = 'São Bernardo do Campo';
    $nomeReferencia = 'Etec Lauro Gomes';

    /* --- Para usar o endereço do próprio paciente (produção), use isto no lugar: ---
    $resUser = $con->query(
        "SELECT Latitude_User, Longitude_User, Cidade_User FROM Cadastro_Users WHERE Id_User = ?",
        [$IdUsuario]
    );
    $dadosUser = ($resUser && $resUser->num_rows > 0) ? $resUser->fetch_assoc() : [];
    $latPaciente = is_numeric($dadosUser['Latitude_User'] ?? null) ? (float)$dadosUser['Latitude_User'] : null;
    $lngPaciente = is_numeric($dadosUser['Longitude_User'] ?? null) ? (float)$dadosUser['Longitude_User'] : null;
    $temLocalizacao = $latPaciente !== null && $lngPaciente !== null;
    $cidadePaciente = $dadosUser['Cidade_User'] ?? '';
    $nomeReferencia = 'Você está aqui';
    --- fim da versão de produção --- */

    // Profissionais credenciados com localização
    $queryMedicos = "SELECT Nome_Profissional, Especialidade_Profissional, Rua_Profissional, Numero_Profissional,
                            Bairro_Profissional, Cidade_Profissional, Num_Tel_Profissional,
                            Latitude_Profissional, Longitude_Profissional
                     FROM Cadastro_Profissionais
                     WHERE Latitude_Profissional IS NOT NULL AND Longitude_Profissional IS NOT NULL";
    $resultadoMedicos = $con->query($queryMedicos);

    $medicosArray = [];
    while ($resultadoMedicos && ($row = $resultadoMedicos->fetch_assoc())) $medicosArray[] = $row;
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Acesso+ | Rede Credenciada</title>
    <link rel="stylesheet" href="css/areaUsuario.css?v=3">
    <!-- Mapa com OpenStreetMap + Leaflet (gratuito, não precisa de chave de API) -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
</head>
<body>
    <?php include 'menuUsuario.php'; ?>

    <header class="area-header">
        <div class="header-content">
            <span class="eyebrow">Rede credenciada</span>
            <h1>Locais e profissionais perto de você</h1>
            <p>Mostramos a rede credenciada a partir da Etec Lauro Gomes (São Bernardo do Campo). Todos os locais têm estrutura adaptada e atendimento acessível.</p>
        </div>
    </header>

    <main>
        <section class="acesso-rapido mt-0">
            <?php if (!$temLocalizacao): ?>
                <div class="alerta-plano aviso" role="status">
                    Não conseguimos localizar o seu endereço pelo CEP do cadastro, então o mapa mostra toda a rede.
                    Atualize o seu CEP para ver os profissionais mais próximos de você.
                </div>
            <?php endif; ?>

            <h2>Mapa da rede credenciada<?php echo $cidadePaciente ? ' — ' . htmlspecialchars($cidadePaciente) : ''; ?></h2>

            <div id="map" class="map-container"></div>

            <h2 class="titulo-lista-rede">Profissionais mais próximos</h2>
            <div id="lista-rede" class="lista-rede">
                <p class="lista-vazia" id="rede-vazia" hidden>Nenhum profissional credenciado com localização cadastrada ainda.</p>
            </div>

            <script>
                const PACIENTE = <?php echo $temLocalizacao ? json_encode(['lat' => $latPaciente, 'lng' => $lngPaciente]) : 'null'; ?>;

                const locaisMedicos = <?php echo json_encode($medicosArray, JSON_UNESCAPED_UNICODE); ?>
                    .map(m => ({ ...m, lat: parseFloat(m.Latitude_Profissional), lng: parseFloat(m.Longitude_Profissional) }))
                    .filter(m => !isNaN(m.lat) && !isNaN(m.lng));

                // Distância em km entre dois pontos (fórmula de Haversine)
                function distanciaKm(a, b) {
                    const R = 6371, rad = x => x * Math.PI / 180;
                    const dLat = rad(b.lat - a.lat), dLng = rad(b.lng - a.lng);
                    const s = Math.sin(dLat / 2) ** 2 + Math.cos(rad(a.lat)) * Math.cos(rad(b.lat)) * Math.sin(dLng / 2) ** 2;
                    return R * 2 * Math.atan2(Math.sqrt(s), Math.sqrt(1 - s));
                }
                function formatarDistancia(km) {
                    return km < 1 ? Math.round(km * 1000) + ' m' : km.toFixed(1).replace('.', ',') + ' km';
                }

                // Se sabemos onde o paciente está, calcula a distância e ordena do mais perto para o mais longe
                if (PACIENTE) {
                    locaisMedicos.forEach(m => { m.distancia = distanciaKm(PACIENTE, m); });
                    locaisMedicos.sort((a, b) => a.distancia - b.distancia);
                }

                const centro = PACIENTE ? [PACIENTE.lat, PACIENTE.lng]
                    : (locaisMedicos.length ? [locaisMedicos[0].lat, locaisMedicos[0].lng] : [-23.5505, -46.6333]);
                const mapa = L.map('map').setView(centro, 12);
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; colaboradores do OpenStreetMap'
                }).addTo(mapa);

                const pontos = [];

                // Marcador do ponto de referência (Etec Lauro Gomes, na apresentação)
                if (PACIENTE) {
                    L.circleMarker([PACIENTE.lat, PACIENTE.lng], {
                        radius: 10, color: '#0f259e', weight: 3, fillColor: '#2668D7', fillOpacity: 0.9
                    }).addTo(mapa).bindPopup('<strong><?php echo htmlspecialchars($nomeReferencia); ?></strong><br>Rua Áurea, 171 — Rudge Ramos, SBC');
                    pontos.push([PACIENTE.lat, PACIENTE.lng]);
                }

                // Um pino por profissional, com nome, especialidade, endereço e distância
                locaisMedicos.forEach(medico => {
                    const endereco = (medico.Rua_Profissional || '') + (medico.Numero_Profissional ? ', ' + medico.Numero_Profissional : '')
                        + (medico.Bairro_Profissional ? ' — ' + medico.Bairro_Profissional : '')
                        + (medico.Cidade_Profissional ? ', ' + medico.Cidade_Profissional : '');

                    const balao = document.createElement('div');
                    const titulo = document.createElement('h3'); titulo.className = 'info-window-title'; titulo.textContent = medico.Nome_Profissional;
                    const esp = document.createElement('p'); esp.className = 'info-window-text'; esp.textContent = medico.Especialidade_Profissional;
                    const end = document.createElement('p'); end.className = 'info-window-text'; end.textContent = endereco;
                    balao.append(titulo, esp, end);
                    if (medico.distancia !== undefined) {
                        const dist = document.createElement('p'); dist.className = 'info-window-text';
                        dist.innerHTML = '<strong>A ' + formatarDistancia(medico.distancia) + ' de você</strong>';
                        balao.append(dist);
                    }
                    medico.marcador = L.marker([medico.lat, medico.lng], { title: medico.Nome_Profissional }).addTo(mapa).bindPopup(balao);
                    pontos.push([medico.lat, medico.lng]);
                });

                // Enquadra o mapa: paciente + os profissionais mais próximos
                if (pontos.length > 1) {
                    const paraEnquadrar = PACIENTE ? [[PACIENTE.lat, PACIENTE.lng], ...locaisMedicos.slice(0, 5).map(m => [m.lat, m.lng])] : pontos;
                    mapa.fitBounds(paraEnquadrar, { padding: [50, 50], maxZoom: 14 });
                }

                // Lista abaixo do mapa, do mais perto para o mais longe
                const lista = document.getElementById('lista-rede');
                if (locaisMedicos.length === 0) {
                    document.getElementById('rede-vazia').hidden = false;
                } else {
                    locaisMedicos.forEach(medico => {
                        const card = document.createElement('button');
                        card.type = 'button';
                        card.className = 'rede-item';

                        const info = document.createElement('div');
                        const nome = document.createElement('h3'); nome.textContent = medico.Nome_Profissional;
                        const esp = document.createElement('p'); esp.className = 'rede-esp'; esp.textContent = medico.Especialidade_Profissional;
                        const end = document.createElement('p'); end.className = 'rede-end';
                        end.textContent = (medico.Bairro_Profissional || '') + (medico.Cidade_Profissional ? ', ' + medico.Cidade_Profissional : '');
                        info.append(nome, esp, end);

                        const dist = document.createElement('span');
                        dist.className = 'rede-dist';
                        dist.textContent = medico.distancia !== undefined ? formatarDistancia(medico.distancia) : 'Ver no mapa';
                        card.append(info, dist);

                        // Clicar no card centraliza o mapa e abre o balão do profissional
                        card.addEventListener('click', () => {
                            mapa.setView([medico.lat, medico.lng], 15);
                            medico.marcador.openPopup();
                            document.getElementById('map').scrollIntoView({ behavior: 'smooth', block: 'center' });
                        });
                        lista.append(card);
                    });
                }
            </script>
        </section>
    </main>

    <footer class="rodape-painel">
        <p>© 2026 Acesso+ | Painel do Beneficiário</p>
    </footer>
</body>
</html>
