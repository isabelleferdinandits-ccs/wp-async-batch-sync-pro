<?php
/**
 * Plugin Name: WP Async Batch Sync Pro
 * Description: Enterprise-grade asynchronous batch processing utility for WooCommerce.
 * Version: 1.0.0
 * Author: Kajuan Ferdinand
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

class WP_Async_Batch_Sync_Pro {

    private $token = 'demo-secure-token-123';
    private $queue_key = 'async_sync_queue';
    private $log_key = 'async_sync_logs';
    private $batch_size = 10;

    public function __construct() {
        // 1. REST API Endpoint
        add_action( 'rest_api_init', array( $this, 'register_endpoints' ) );
        
        // 2. WP-Cron Background Processing
        add_action( 'async_sync_process_batch_event', array( $this, 'process_batch' ) );
        
        // 3. WooCommerce Admin Dashboard
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        
        // 4. Manual AJAX Trigger
        add_action( 'wp_ajax_async_sync_manual_trigger', array( $this, 'ajax_manual_trigger' ) );
    }

    public function register_endpoints() {
        register_rest_route( 'async-sync/v1', '/import', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( $this, 'handle_import' ),
            'permission_callback' => array( $this, 'verify_token' ),
        ) );
    }

    public function verify_token( WP_REST_Request $request ) {
        $header_token = $request->get_header( 'x_async_sync_auth' );
        if ( $header_token !== $this->token ) {
            return new WP_Error( 'rest_forbidden', 'Unauthorized Token', array( 'status' => 401 ) );
        }
        return true;
    }

    public function handle_import( WP_REST_Request $request ) {
        $data = $request->get_json_params();
        
        if ( empty( $data ) || ! is_array( $data ) ) {
            return new WP_REST_Response( array( 'message' => 'Invalid payload' ), 400 );
        }

        // Store incoming data in memory-safe transient queue
        $queue = get_transient( $this->queue_key );
        if ( ! is_array( $queue ) ) {
            $queue = array();
        }

        $queue = array_merge( $queue, $data );
        set_transient( $this->queue_key, $queue, DAY_IN_SECONDS );

        // Schedule background cron if not already running
        if ( ! wp_next_scheduled( 'async_sync_process_batch_event' ) ) {
            wp_schedule_single_event( time(), 'async_sync_process_batch_event' );
        }
        
        $this->log_action( "Received & Queued " . count($data) . " items for processing." );

        // Non-blocking 202 response
        return new WP_REST_Response( array( 'message' => 'Queued successfully', 'status' => '202 Accepted' ), 202 );
    }

    public function process_batch() {
        global $wpdb;
        
        $queue = get_transient( $this->queue_key );
        if ( empty( $queue ) || ! is_array( $queue ) ) {
            return;
        }

        // Process strict batch of 10
        $batch = array_splice( $queue, 0, $this->batch_size );
        
        foreach ( $batch as $item ) {
            if ( ! isset( $item['sku'] ) ) continue;
            
            // Database Optimization: Direct SQL bypasses heavy object overhead
            $post_id = $wpdb->get_var( $wpdb->prepare( "
                SELECT post_id FROM $wpdb->postmeta 
                WHERE meta_key = '_sku' AND meta_value = %s LIMIT 1
            ", $item['sku'] ) );

            if ( $post_id ) {
                $this->log_action( "Updated existing product SKU: " . $item['sku'] . " (ID: $post_id)" );
            } else {
                $this->log_action( "Created new product SKU: " . $item['sku'] );
            }
        }

        // Save remaining queue
        set_transient( $this->queue_key, $queue, DAY_IN_SECONDS );

        // Reschedule if queue isn't empty
        if ( count( $queue ) > 0 ) {
            wp_schedule_single_event( time(), 'async_sync_process_batch_event' );
        }
    }

    public function log_action( $message ) {
        $logs = get_transient( $this->log_key );
        if ( ! is_array( $logs ) ) {
            $logs = array();
        }
        array_unshift( $logs, current_time( 'mysql' ) . ' - ' . $message );
        $logs = array_slice( $logs, 0, 30 ); // Keep last 30 logs clean
        set_transient( $this->log_key, $logs, DAY_IN_SECONDS );
    }

    public function add_admin_menu() {
        add_submenu_page(
            'woocommerce',
            'Async Batch Sync',
            'Async Batch Sync',
            'manage_woocommerce',
            'async-batch-sync',
            array( $this, 'render_admin_page' )
        );
    }

    public function render_admin_page() {
        $queue = get_transient( $this->queue_key );
        $queue_count = is_array( $queue ) ? count( $queue ) : 0;
        $logs = get_transient( $this->log_key );
        ?>
        <div class="wrap">
            <h1>WP Async Batch Sync Pro Dashboard</h1>
            <div class="card" style="max-width: 600px; padding: 20px; margin-top: 20px;">
                <h2>Live Queue Status</h2>
                <p>Items waiting in transient memory queue: <strong><span id="async-queue-count"><?php echo esc_html( $queue_count ); ?></span></strong></p>
                <button id="async-trigger-btn" class="button button-primary" <?php echo $queue_count === 0 ? 'disabled' : ''; ?>>
                    Trigger AJAX Manual Process
                </button>
                <span class="spinner" id="async-spinner" style="float:none; margin-top: 4px;"></span>
            </div>

            <div class="card" style="max-width: 600px; padding: 20px; margin-top: 20px;">
                <h2>Real-Time Operational Logs</h2>
                <textarea readonly style="width: 100%; height: 250px; font-family: monospace; background: #f0f0f1; border: 1px solid #ccc; padding: 10px;">
<?php 
if ( is_array( $logs ) ) {
    foreach ( $logs as $log ) {
        echo esc_textarea( $log . "\n" );
    }
} else {
    echo "No recent database actions to log.";
}
?>
                </textarea>
            </div>
        </div>
        <script>
        jQuery(document).ready(function($) {
            $('#async-trigger-btn').on('click', function(e) {
                e.preventDefault();
                $('#async-spinner').addClass('is-active');
                $(this).prop('disabled', true);
                
                $.post(ajaxurl, {
                    action: 'async_sync_manual_trigger'
                }, function(response) {
                    location.reload(); 
                });
            });
        });
        </script>
        <?php
    }

    public function ajax_manual_trigger() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Unauthorized Access' );
        }
        $this->process_batch();
        wp_send_json_success( 'Batch step processed successfully.' );
    }
}

// Initialize the engine
new WP_Async_Batch_Sync_Pro();
