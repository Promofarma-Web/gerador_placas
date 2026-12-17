<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Enums\TypePages;

/** Linha da ETIQUETA_PLACAS_RESULTADO como a fila a lê: colunas e normalização (extraído de DailyProductsQuery) */
final class LinhaResultado
{
    /** Colunas lidas: as do StorePapersGenerator::payload() e do NotificationPaperQuery, mais as de controle da fila */
    public const COLUNAS = [
        'ID',
        'LOJA',
        'IMPRESSAO_ETIQUETA_PLACA',
        'CRIADO_EM',
        'ID_TEMPLATE',
        'PROCFIT_TIPO',
        'PRODUTO',
        'FAMILIA_PRODUTO',
        'EAN',
        'DESCRICAO_REDUZIDA',
        'TOTAL_IMPRESSOES',
        'PRECO_MAXIMO',
        'PRECO_VENDA',
        'PRECO_PROMOCAO',
        'SUBTITULO_1',
        'SUBTITULO_2',
        'DATA_INICIAL',
        'DATA_FINAL',
        'DATA_VALIDADE_PRODUTO',
        'LEVE',
        'PAGUE',
        'TITULO_PROMOCAO_2',
        'VALIDADE',
        'TIPO_FOLHA',
        'COR_PLANO_FUNDO',
    ];

    /**
     * Devolve uma cópia com as mesmas transformações de DailyProductsQuery::getDailyProducts().
     * As propriedades saem sempre em maiúsculo, seja qual for a caixa devolvida pelo driver
     * (o SQL Server devolve a caixa declarada; o código antigo lia `loja` em minúsculo).
     */
    public static function normalizar(object $linha): object
    {
        $item = (object) array_change_key_case(get_object_vars($linha), CASE_UPPER);

        /** Colunas CHAR do SQL Server podem vir completadas com espaços à direita */
        foreach (['PROCFIT_TIPO', 'TIPO_FOLHA'] as $coluna) {
            if (isset($item->$coluna) && is_string($item->$coluna)) {
                $item->$coluna = trim($item->$coluna);
            }
        }

        $item->TIPO_TEMPLATE = match (true) {
            in_array((int) $item->ID_TEMPLATE, [91, 92, 93]) => 1,
            in_array((int) $item->ID_TEMPLATE, [94, 95]) => 3,
            default => 2,
        };

        /** Valor da tabela antes da troca abaixo, usado no Por_2 do Promoclube */
        $item->PRECO_PROMOCAO_ORIGINAL = $item->PRECO_PROMOCAO ?? null;

        $item->PRECO_PROMOCAO = TypePages::precoPromocao(
            $item->PROCFIT_TIPO ?? null,
            $item->PRECO_PROMOCAO ?? null,
            $item->PRECO_VENDA ?? null,
            $item->PRECO_MAXIMO ?? null,
            $item->SUBTITULO_2 ?? null,
        );

        /** Valor da tabela antes do preenchimento abaixo: promoção sem data final de verdade não é vigente */
        $item->DATA_FINAL_ORIGINAL = $item->DATA_FINAL ?? null;

        if (($item->DATA_FINAL ?? null) == null) {
            $item->DATA_FINAL = $item->DATA_VALIDADE_PRODUTO ?? null;
        }

        return $item;
    }
}
