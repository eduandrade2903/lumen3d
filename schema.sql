PRAGMA foreign_keys = ON;

-- ============================================================================
-- LUMEN 3D MANAGER — NÚCLEO GLOBAL DE ESTOQUE (ERP CORE) + EXTENSÃO 3D
-- Banco de Dados: SQLite 3
-- ============================================================================

-- 1. Unidades de Medida e Conversão (ex.: kg -> g, L -> ml, UN -> UN)
CREATE TABLE IF NOT EXISTS unidades_medida (
    codigo TEXT PRIMARY KEY,
    nome TEXT NOT NULL,
    grandeza TEXT NOT NULL CHECK (grandeza IN ('UNIDADE', 'MASSA', 'VOLUME', 'COMPRIMENTO')),
    unidade_base_codigo TEXT NOT NULL,
    fator_para_base REAL NOT NULL DEFAULT 1 CHECK (fator_para_base > 0),
    FOREIGN KEY (unidade_base_codigo) REFERENCES unidades_medida(codigo) ON DELETE RESTRICT
);

-- 2. Categorias Hierárquicas do Catálogo
CREATE TABLE IF NOT EXISTS categorias (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL,
    categoria_pai_id INTEGER DEFAULT NULL,
    ativo INTEGER NOT NULL DEFAULT 1 CHECK (ativo IN (0, 1)),
    FOREIGN KEY (categoria_pai_id) REFERENCES categorias(id) ON DELETE SET NULL
);

-- 3. Locais de Armazenamento (Oficina, Depósitos, Lojas Consignadas, Terceiros)
CREATE TABLE IF NOT EXISTS locais (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL UNIQUE,
    tipo TEXT NOT NULL CHECK (tipo IN ('OFICINA', 'DEPOSITO', 'LOJA', 'TERCEIRO')),
    percentual_comissao REAL NOT NULL DEFAULT 0 CHECK (percentual_comissao >= 0 AND percentual_comissao <= 100),
    responsavel TEXT DEFAULT NULL,
    telefone TEXT DEFAULT NULL,
    observacoes TEXT DEFAULT NULL,
    ativo INTEGER NOT NULL DEFAULT 1 CHECK (ativo IN (0, 1)),
    criado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- 4. Catálogo Mestre Global de Itens (Agnóstico ao nicho)
CREATE TABLE IF NOT EXISTS produtos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    sku TEXT UNIQUE DEFAULT NULL,
    nome TEXT NOT NULL,
    categoria_id INTEGER DEFAULT NULL,
    natureza TEXT NOT NULL CHECK (natureza IN ('INSUMO', 'PRODUTO', 'EMBALAGEM', 'ACESSORIO', 'REVENDA')),
    unidade_base_codigo TEXT NOT NULL,
    custo_referencia REAL NOT NULL DEFAULT 0 CHECK (custo_referencia >= 0),
    unidade_custo_codigo TEXT NOT NULL,
    preco_venda REAL NOT NULL DEFAULT 0 CHECK (preco_venda >= 0),
    estoque_minimo REAL NOT NULL DEFAULT 0 CHECK (estoque_minimo >= 0),
    controla_estoque INTEGER NOT NULL DEFAULT 1 CHECK (controla_estoque IN (0, 1)),
    ativo INTEGER NOT NULL DEFAULT 1 CHECK (ativo IN (0, 1)),
    criado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (categoria_id) REFERENCES categorias(id) ON DELETE SET NULL,
    FOREIGN KEY (unidade_base_codigo) REFERENCES unidades_medida(codigo) ON DELETE RESTRICT,
    FOREIGN KEY (unidade_custo_codigo) REFERENCES unidades_medida(codigo) ON DELETE RESTRICT
);

-- 5. Extensão de Domínio 3D (Relação 1:1 com produtos)
CREATE TABLE IF NOT EXISTS produtos_detalhes_3d (
    produto_id INTEGER PRIMARY KEY,
    marca TEXT DEFAULT NULL,
    tipo_material TEXT DEFAULT NULL,
    cor TEXT DEFAULT NULL,
    modo_producao TEXT DEFAULT NULL CHECK (modo_producao IS NULL OR modo_producao IN ('UNICA', 'MONTADA')),
    peso_total_g REAL NOT NULL DEFAULT 0 CHECK (peso_total_g >= 0),
    tempo_impressao_min INTEGER NOT NULL DEFAULT 0 CHECK (tempo_impressao_min >= 0),
    FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE
);

-- 6. Ficha Técnica / BOM (Bill of Materials Global)
-- Suporta Peça Única (parte_nome = NULL) e Peça Montada (parte_nome preenchido),
-- além de insumos diversos (filamento em g, embalagem/ímã em UN, resina em ml).
CREATE TABLE IF NOT EXISTS ficha_tecnica (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    produto_id INTEGER NOT NULL,
    insumo_id INTEGER NOT NULL,
    parte_nome TEXT DEFAULT NULL,
    quantidade_base REAL NOT NULL CHECK (quantidade_base > 0),
    tempo_min INTEGER NOT NULL DEFAULT 0 CHECK (tempo_min >= 0),
    CHECK (produto_id != insumo_id),
    FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE,
    FOREIGN KEY (insumo_id) REFERENCES produtos(id) ON DELETE RESTRICT
);

-- 7. Cabeçalho de Operações/Documentos de Estoque (Produção, Romaneio, Inventário, Venda)
CREATE TABLE IF NOT EXISTS operacoes_estoque (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo_documento TEXT UNIQUE DEFAULT NULL,
    tipo_operacao TEXT NOT NULL CHECK (tipo_operacao IN ('PRODUCAO', 'COMPRA', 'VENDA', 'TRANSFERENCIA', 'CONSIGNACAO', 'INVENTARIO', 'AVULSA')),
    data_operacao TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    local_origem_id INTEGER DEFAULT NULL,
    local_destino_id INTEGER DEFAULT NULL,
    observacao TEXT DEFAULT NULL,
    criado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (local_origem_id) REFERENCES locais(id) ON DELETE RESTRICT,
    FOREIGN KEY (local_destino_id) REFERENCES locais(id) ON DELETE RESTRICT
);

-- 8. Movimentações de Estoque (Ledger imutável com snapshot financeiro)
-- Quantidade sempre > 0 na unidade_base do produto.
-- Direção definida por local_origem_id (saída) e local_destino_id (entrada).
CREATE TABLE IF NOT EXISTS movimentacoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    operacao_id INTEGER DEFAULT NULL,
    data_movimentacao TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    tipo TEXT NOT NULL CHECK (tipo IN ('ENTRADA', 'SAIDA', 'TRANSFERENCIA', 'VENDA', 'CONSUMO_PRODUCAO', 'AJUSTE_INVENTARIO', 'ESTORNO')),
    produto_id INTEGER NOT NULL,
    local_origem_id INTEGER DEFAULT NULL,
    local_destino_id INTEGER DEFAULT NULL,
    quantidade REAL NOT NULL CHECK (quantidade > 0),
    valor_unitario REAL NOT NULL DEFAULT 0 CHECK (valor_unitario >= 0),
    valor_bruto REAL NOT NULL DEFAULT 0 CHECK (valor_bruto >= 0),
    percentual_comissao REAL NOT NULL DEFAULT 0 CHECK (percentual_comissao >= 0 AND percentual_comissao <= 100),
    valor_comissao REAL NOT NULL DEFAULT 0 CHECK (valor_comissao >= 0),
    valor_liquido REAL NOT NULL DEFAULT 0,
    observacao TEXT DEFAULT NULL,
    CHECK (local_origem_id IS NOT NULL OR local_destino_id IS NOT NULL),
    CHECK (local_origem_id IS NULL OR local_destino_id IS NULL OR local_origem_id != local_destino_id),
    FOREIGN KEY (operacao_id) REFERENCES operacoes_estoque(id) ON DELETE RESTRICT,
    FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE RESTRICT,
    FOREIGN KEY (local_origem_id) REFERENCES locais(id) ON DELETE RESTRICT,
    FOREIGN KEY (local_destino_id) REFERENCES locais(id) ON DELETE RESTRICT
);

-- 9. Saldos de Estoque (Projeção materializada atualizada via Triggers)
CREATE TABLE IF NOT EXISTS saldos_estoque (
    produto_id INTEGER NOT NULL,
    local_id INTEGER NOT NULL,
    quantidade REAL NOT NULL DEFAULT 0,
    atualizado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    PRIMARY KEY (produto_id, local_id),
    FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE RESTRICT,
    FOREIGN KEY (local_id) REFERENCES locais(id) ON DELETE RESTRICT
);

-- ============================================================================
-- TRIGGERS AUTOMÁTICOS DE SALDO
-- ============================================================================

-- Soma saldo no local de destino sempre que houver entrada/transferência/ajuste positivo
CREATE TRIGGER IF NOT EXISTS trg_movimentacoes_entrada_destino
AFTER INSERT ON movimentacoes
WHEN NEW.local_destino_id IS NOT NULL
BEGIN
    INSERT INTO saldos_estoque (produto_id, local_id, quantidade, atualizado_em)
    VALUES (NEW.produto_id, NEW.local_destino_id, NEW.quantidade, datetime('now', 'localtime'))
    ON CONFLICT (produto_id, local_id) DO UPDATE SET
        quantidade = saldos_estoque.quantidade + excluded.quantidade,
        atualizado_em = datetime('now', 'localtime');
END;

-- Subtrai saldo no local de origem sempre que houver saída/venda/consumo/transferência/ajuste negativo
CREATE TRIGGER IF NOT EXISTS trg_movimentacoes_saida_origem
AFTER INSERT ON movimentacoes
WHEN NEW.local_origem_id IS NOT NULL
BEGIN
    INSERT INTO saldos_estoque (produto_id, local_id, quantidade, atualizado_em)
    VALUES (NEW.produto_id, NEW.local_origem_id, -NEW.quantidade, datetime('now', 'localtime'))
    ON CONFLICT (produto_id, local_id) DO UPDATE SET
        quantidade = saldos_estoque.quantidade + excluded.quantidade,
        atualizado_em = datetime('now', 'localtime');
END;

-- ============================================================================
-- ÍNDICES PARA PERFORMANCE (Painel, Inventário, Romaneio e Relatórios)
-- ============================================================================

CREATE INDEX IF NOT EXISTS idx_produtos_natureza ON produtos(natureza);
CREATE INDEX IF NOT EXISTS idx_produtos_categoria ON produtos(categoria_id);
CREATE INDEX IF NOT EXISTS idx_ficha_tecnica_produto ON ficha_tecnica(produto_id);
CREATE INDEX IF NOT EXISTS idx_ficha_tecnica_insumo ON ficha_tecnica(insumo_id);
CREATE INDEX IF NOT EXISTS idx_operacoes_tipo_data ON operacoes_estoque(tipo_operacao, data_operacao);
CREATE INDEX IF NOT EXISTS idx_movimentacoes_data ON movimentacoes(data_movimentacao);
CREATE INDEX IF NOT EXISTS idx_movimentacoes_produto ON movimentacoes(produto_id);
CREATE INDEX IF NOT EXISTS idx_movimentacoes_operacao ON movimentacoes(operacao_id);
CREATE INDEX IF NOT EXISTS idx_movimentacoes_tipo ON movimentacoes(tipo);
CREATE INDEX IF NOT EXISTS idx_movimentacoes_origem ON movimentacoes(local_origem_id);
CREATE INDEX IF NOT EXISTS idx_movimentacoes_destino ON movimentacoes(local_destino_id);

-- ============================================================================
-- SEEDS INICIAIS (Idempotentes)
-- ============================================================================

INSERT OR IGNORE INTO unidades_medida (codigo, nome, grandeza, unidade_base_codigo, fator_para_base) VALUES
    ('UN', 'Unidade', 'UNIDADE', 'UN', 1),
    ('g', 'Grama', 'MASSA', 'g', 1),
    ('kg', 'Quilograma', 'MASSA', 'g', 1000),
    ('ml', 'Mililitro', 'VOLUME', 'ml', 1),
    ('L', 'Litro', 'VOLUME', 'ml', 1000),
    ('cm', 'Centímetro', 'COMPRIMENTO', 'cm', 1),
    ('m', 'Metro', 'COMPRIMENTO', 'cm', 100);

INSERT OR IGNORE INTO locais (nome, tipo, percentual_comissao, observacoes) VALUES
    ('Oficina', 'OFICINA', 0, 'Estoque interno principal e área de produção 3D');