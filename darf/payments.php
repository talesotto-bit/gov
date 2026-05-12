<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// --- CONFIGURAÇÕES ---
define('SKALEPAY_API_SECRET_KEY', 'sk_live_v2fip0vdYjknw9FDmPNhxf34s7NcKqK7CrBegvuPKq');
define('SKALEPAY_API_BASE_URL', 'https://api.conta.skalepay.com.br/v1' );
define('UTMIFY_API_TOKEN', 'yB95BvV4EcfshrgPqNaorc521Gk3BcwAW4sU');
define('UTMIFY_API_URL', 'https://api.utmify.com.br/api-credentials/orders' );

// --- FUNÇÕES AUXILIARES ---

function makeRequest($url, $method = 'GET', $headers = [], $payload = null) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($payload) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        }
    }
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE );
    $error = curl_error($ch);
    curl_close($ch);
    if ($error || $http_code >= 400 ) {
        error_log("Erro na requisição para $url: $error | HTTP: $http_code | Resposta: $response\n", 3, 'api_errors.log' );
        return null;
    }
    return json_decode($response, true);
}

/**
 * **FUNÇÃO CORRIGIDA PARA ENVIAR DADOS PARA A UTMIFY**
 */
function sendToUtmify($orderData) {
    // Garante que o e-mail nunca seja nulo
    $customerEmail = $orderData['customer']['email'] ?? strtolower(str_replace(' ', '.', $orderData['customer']['name'])) . rand(100, 999) . '@email.com';

    // **CORREÇÃO 1: Monta o payload no formato exato que a UTMify espera**
    $utmifyPayload = [
        'orderId'       => $orderData['orderId'],
        'platform'      => 'SkalePay',
        'paymentMethod' => 'pix',
        'status'        => $orderData['status'],
        'createdAt'     => date('Y-m-d H:i:s'),
        'approvedDate'  => $orderData['approvedDate'] ?? null,
        'customer'      => [
            'name'     => $orderData['customer']['name'],
            'email'    => $customerEmail,
            'phone'    => $orderData['customer']['phone'],
            'document' => preg_replace('/\D/', '', $orderData['customer']['cpf']),
            'ip'       => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
        ],
        'products' => [[
            'id'            => 'PROD-REG-FISCAL-01', // ID Fixo para o produto
            'name'          => 'Regularização de Débito Fiscal',
            'planId'        => 'PLN-REG-01', // ID Fixo para o plano
            'planName'      => 'Plano de Regularização Único', // Nome Fixo para o plano
            'quantity'      => 1,
            'priceInCents'  => $orderData['amount']
        ]],
        "trackingParameters" => [ // Garante que seja um objeto
            "utm_campaign" => $orderData["trackingParameters"]["utm_campaign"] ?? null,
            "utm_content"  => $orderData["trackingParameters"]["utm_content"] ?? null,
            "utm_medium"   => $orderData["trackingParameters"]["utm_medium"] ?? null,
            "utm_source"   => $orderData["trackingParameters"]["utm_source"] ?? null,
            "utm_term"     => $orderData["trackingParameters"]["utm_term"] ?? null
        ],
        'commission' => [ // Adiciona os campos de comissão obrigatórios
            'totalPriceInCents'     => $orderData['amount'],
            'gatewayFeeInCents'     => 0, // Pode ser um valor fixo ou calculado se souber a taxa
            'userCommissionInCents' => $orderData['amount'] // Comissão total
        ],
        'isTest' => false
    ];

    $headers = ["Content-Type: application/json", "x-api-token: " . UTMIFY_API_TOKEN];
    makeRequest(UTMIFY_API_URL, 'POST', $headers, $utmifyPayload);
}

// --- LÓGICA PRINCIPAL ---
try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (json_last_error() !== JSON_ERROR_NONE) throw new Exception('JSON inválido');

    $action = $input['action'] ?? null;

    if ($action === 'generate_pix') {
        if (empty($input['customer']['name']) || empty($input['customer']['cpf']) || empty($input['customer']['phone'])) {
            throw new Exception('Dados do cliente (nome, CPF e telefone) são obrigatórios.');
        }

        $customerPayload = [
            'document' => ['number' => preg_replace('/\D/', '', $input['customer']['cpf']), 'type' => 'cpf'],
            'name'     => $input['customer']['name'],
            'email'    => strtolower(str_replace(' ', '.', $input['customer']['name'])) . rand(100, 999) . '@email.com',
            'phone'    => preg_replace('/\D/', '', $input['customer']['phone'])
        ];

        $transaction_data = [
            'customer'      => $customerPayload,
            'amount'        => $input['amount'] ?? 16139,
            'paymentMethod' => 'pix',
            'items'         => $input['items'] ?? [['tangible' => false, 'title' => 'Regularização de Débito Fiscal', 'unitPrice' => 16139, 'quantity' => 1]]
        ];

        $skaleResponse = makeRequest(
            SKALEPAY_API_BASE_URL . '/transactions', 'POST',
            ['Content-Type: application/json', 'Authorization: Basic ' . base64_encode(SKALEPAY_API_SECRET_KEY . ':x')],
            $transaction_data
        );

        if ($skaleResponse) {
            // **CORREÇÃO 2: Passa os dados corretos para a função da UTMify**
            sendToUtmify([
                'orderId'    => $skaleResponse['id'],
                'status'     => 'waiting_payment',
                'amount'     => $skaleResponse['amount'],
                'customer'   => $input['customer'], // Passa o objeto customer inteiro
                'trackingParameters' => $input['trackingParameters'] ?? []
            ]);

            echo json_encode(['success' => true, 'transaction_id' => $skaleResponse['id'], 'pixCode' => $skaleResponse['pix']['qrcode'], 'valor' => $skaleResponse['amount']]);
        } else {
            throw new Exception('Erro ao gerar transação na SkalePay.');
        }

    } elseif ($action === 'check_status') {
        $transactionId = $input['transaction_id'] ?? null;
        if (!$transactionId) throw new Exception('ID da transação não fornecido.');

        $skaleResponse = makeRequest(
            SKALEPAY_API_BASE_URL . '/transactions/' . $transactionId, 'GET',
            ['Authorization: Basic ' . base64_encode(SKALEPAY_API_SECRET_KEY . ':x')]
        );

        if ($skaleResponse && isset($skaleResponse['status'])) {
            $status = $skaleResponse['status'];
            if ($status === 'paid') {
                // **CORREÇÃO 3: Monta os dados para a UTMify no formato correto**
                sendToUtmify([
                    'orderId'      => $skaleResponse['id'],
                    'status'       => 'paid',
                    'amount'       => $skaleResponse['amount'],
                    'approvedDate' => date('Y-m-d H:i:s'),
                    'customer'     => [
                        'name'  => $skaleResponse['customer']['name'],
                        'email' => $skaleResponse['customer']['email'],
                        'phone' => $skaleResponse['customer']['phone'],
                        'cpf'   => $skaleResponse['customer']['document']['number']
                    ],
                    'trackingParameters' => $input['trackingParameters'] ?? []
                ]);
            }
            echo json_encode(['success' => true, 'status' => $status]);
        } else {
            throw new Exception('Não foi possível verificar o status da transação.');
        }

    } else {
        throw new Exception('Ação inválida ou não especificada.');
    }

} catch (Exception $e) {
    http_response_code(400 );
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
