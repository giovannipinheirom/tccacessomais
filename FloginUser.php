<?php
    session_start();

    include "conexao.php";

    if(isset($_POST['submit']) && !empty($_POST['CPF']) && !empty($_POST['senha']))
    {
        $CPF = $_POST['CPF'];
        $senha = $_POST['senha'];

        // Aceita o CPF com ou sem pontuação (cadastros feitos pelo aplicativo gravam o CPF formatado)
        $cpfDigitos = preg_replace('/\D/', '', $CPF);
        $comando = "SELECT * FROM Cadastro_Users WHERE CPF_User = ? OR REPLACE(REPLACE(CPF_User, '.', ''), '-', '') = ? LIMIT 1";

        $resultado = $con->query($comando, [$CPF, $cpfDigitos]);
        $usuario = $resultado ? $resultado->fetch_assoc() : null;

        // A senha é conferida pelo hash (password_verify), nunca comparada em texto puro no SQL
        if(!$usuario || !login_senha_ok($senha, $usuario['Senha_User']))
            {
                unset($_SESSION['CPF']);
                unset($_SESSION['senha']);
                unset($_SESSION['nome']);
                echo "<script>
                    alert('CPF ou senha incorretos. Confira os dados e tente novamente.');
                    window.location.href = 'loginUser.html';
                    </script>";
                    exit();
            }
        else
        {
            // Cadastros antigos (senha sem criptografia) são convertidos para hash no primeiro login
            // (no modo apresentação não reescreve a senha, para não trocar pela senha digitada por engano)
            if (!MODO_APRESENTACAO && senha_precisa_hash($usuario['Senha_User'])) {
                $con->query("UPDATE Cadastro_Users SET Senha_User = ? WHERE Id_User = ?", [senha_hash($senha), (int)$usuario['Id_User']]);
            }
            session_regenerate_id(true);


            $_SESSION['CPF'] = $CPF;
            $_SESSION['nome'] = $usuario['Nome_User'];
            $_SESSION['id'] = $usuario['Id_User'];
            $_SESSION['tipo_conta'] = 'paciente'; // NOVO: Define a permissão correta
            
            // Volta para a página que o paciente tentou abrir (somente páginas da área do paciente)
            $destinos = ['areaUsuario.php', 'agendamentos.php', 'redeCredenciada.php', 'meuPlano.php', 'financeiro.php', 'pagarPlano.php'];
            $voltar = $_POST['voltar'] ?? '';
            header("location: " . (in_array($voltar, $destinos, true) ? $voltar : 'areaUsuario.php'));
            exit();
        }
    }
    else
    {
        //Não deixa acessar a página via barra de pesquisa se não houver login
        header('location: loginUser.html');
        exit();
    }
?>